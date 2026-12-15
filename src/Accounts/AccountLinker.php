<?php

declare(strict_types=1);

namespace Laravel\Converse\Accounts;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Concerns\BuildsCacheKeys;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\Drivers\AuthorizesAccounts;
use Laravel\Converse\Contracts\Drivers\KeysAccounts;
use Laravel\Converse\Contracts\Drivers\ProvidesDeepLinks;
use Laravel\Converse\Contracts\Drivers\SupportsGetUsers;
use Laravel\Converse\Events\AccountLinked;
use Laravel\Converse\Exceptions\ConverseException;
use Laravel\Converse\Exceptions\UnsupportedCacheStoreException;
use Laravel\Converse\Jobs\FinishAccountLink;
use Laravel\Converse\Models\LinkedAccount;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

class AccountLinker
{
    use BuildsCacheKeys;

    protected const string CODE_PREFIX = 'link-';

    protected const int CODE_LENGTH = 24;

    protected const string RAW_CODE_PATTERN = self::CODE_PREFIX.'[A-Za-z0-9]{'.self::CODE_LENGTH.'}';

    protected const string CODE_PATTERN = '/^'.self::RAW_CODE_PATTERN.'$/';

    protected const string EXPOSED_CODE_PATTERN = '/'.self::RAW_CODE_PATTERN.'/';

    protected const int CLAIM_LOCK_SECONDS = 10;

    /** @var (Closure(PendingLink, Request): mixed)|null */
    protected ?Closure $view = null;

    public function __construct(
        protected Repository $cache,
        protected BotRegistrar $registrar,
    ) {}

    public function key(string $connection, User $user): ?string
    {
        if ($user->isAnonymous() || $user->isBot() || $user->isSelf()) {
            return null;
        }

        $driver = $this->registrar->connection($connection);

        return $driver instanceof KeysAccounts ? $driver->accountKey($user) : $user->id();
    }

    public function find(string $connection, User $user): ?LinkedAccount
    {
        $key = $this->key($connection, $user);

        return $key === null ? null : $this->linked($connection, $key);
    }

    public function linked(string $connection, string $key): ?LinkedAccount
    {
        return LinkedAccount::query()->where('connection', $connection)->where('external_id', $key)->first();
    }

    public function account(string $connection, User $user): ?Model
    {
        $account = $this->find($connection, $user)?->account;

        return $account instanceof Model ? $account : null;
    }

    public function link(string $connection, User $user, Model $account): LinkedAccount
    {
        $key = $this->key($connection, $user) ?? throw new ConverseException("User [{$user->id()}] on connection [{$connection}] cannot be linked to an account.");

        $linked = LinkedAccount::query()->updateOrCreate(
            ['connection' => $connection, 'external_id' => $key],
            ['external_user' => $user->toArray(), 'account_type' => $account->getMorphClass(), 'account_id' => $account->getKey()],
        );

        event(new AccountLinked($linked, $account));

        return $linked;
    }

    public function unlink(string $connection, User $user): bool
    {
        return $this->find($connection, $user)?->delete() === true;
    }

    public function request(BotEvent $event, Thread $thread, bool $ephemeral = false): PendingLink
    {
        $outstanding = $this->cache->get($this->requestKey($event));
        $link = is_string($outstanding) ? $this->pending($outstanding) : null;

        if ($link instanceof PendingLink) {
            return $link;
        }

        $link = new PendingLink(
            token: Str::random(40),
            bot: (string) $event->thread()->bot(),
            connection: $event->thread()->connection(),
            user: $this->describe($event->thread()->connection(), $event->user()),
            thread: $thread,
            ephemeral: $ephemeral,
            messageId: $event instanceof Message ? $event->storageId() : null,
            expiresAt: CarbonImmutable::now()->addSeconds($this->ttl()),
        );

        $this->cache->put($this->linkKey($link->token()), $link->toStoredArray(), $this->ttl());
        $this->cache->put($this->requestKey($event), $link->token(), $this->ttl());

        return $link;
    }

    public function firstPublicPrompt(BotEvent $event): bool
    {
        return $this->cache->add($this->cacheKey('account-prompt', null, $event->thread()->encode(), $event->user()->id()), true, $this->ttl());
    }

    public function firstConfirmation(PendingLink $link): bool
    {
        return $this->cache->add($this->cacheKey('account-linked', null, $link->token()), true, $this->ttl());
    }

    public function linkUrl(PendingLink $link): string
    {
        return $this->registrar->connection($link->connection()) instanceof AuthorizesAccounts
            ? route('converse.accounts.authorize', ['connection' => $link->connection(), 'link' => $link->token()])
            : route('converse.accounts.link', ['token' => $link->token()]);
    }

    public function pending(string $token): ?PendingLink
    {
        $payload = $this->cache->get($this->linkKey($token));

        return is_array($payload) ? PendingLink::fromStoredArray($payload) : null;
    }

    public function confirmable(string $token): ?PendingLink
    {
        $link = $this->pending($token);

        return $link instanceof PendingLink && ! $this->registrar->connection($link->connection()) instanceof AuthorizesAccounts ? $link : null;
    }

    public function claim(string $token): ?PendingLink
    {
        $payload = $this->pull($this->linkKey($token));

        return is_array($payload) ? PendingLink::fromStoredArray($payload) : null;
    }

    public function complete(PendingLink $link, Model $account): LinkedAccount
    {
        $linked = $this->link($link->connection(), $link->user(), $account);

        FinishAccountLink::dispatch($link->toStoredArray());

        return $linked;
    }

    public function code(Model $account, string $connection): LinkCode
    {
        $code = static::CODE_PREFIX.Str::random(static::CODE_LENGTH);

        if (! $this->registrar->connection($connection) instanceof AuthorizesAccounts) {
            $this->cache->put($this->codeKey($connection, $code), ['type' => $account->getMorphClass(), 'id' => $account->getKey()], $this->ttl());
        }

        return new LinkCode($code, $connection, $this->codeUrl($connection, $code), CarbonImmutable::now()->addSeconds($this->ttl()));
    }

    public function redeem(BotEvent $event): bool
    {
        if (! $event->isDirectMessage()) {
            $this->revokeExposed($event);

            return false;
        }

        $code = Str::trim($this->text($event));
        $connection = $event->thread()->connection();

        if ($event instanceof MessageUpdated || ($event instanceof Command && $event->name() !== 'start') || preg_match(static::CODE_PATTERN, $code) !== 1) {
            return false;
        }

        $key = $this->key($connection, $event->user());

        if ($key === null) {
            return false;
        }

        $payload = $this->pull($this->codeKey($connection, $code));
        $account = is_array($payload) ? $this->resolveAccount($payload) : null;

        $event->thread()->send(match (true) {
            ! $account instanceof Model => $this->cache->get($this->redeemedKey($connection, $code)) === $key ? $this->linkedMessage() : $this->expiredMessage(),
            $this->linked($connection, $key)?->isOwnedBy($account) === false => $this->conflictMessage(),
            default => $this->linkWithCode($connection, $code, $event->user(), $account),
        });

        return true;
    }

    protected function revokeExposed(BotEvent $event): void
    {
        preg_match_all(static::EXPOSED_CODE_PATTERN, $this->text($event), $exposed);

        foreach ($exposed[0] as $code) {
            foreach (array_keys((array) config('converse.connections', [])) as $name) {
                $this->cache->forget($this->codeKey((string) $name, $code));
            }
        }
    }

    protected function linkWithCode(string $connection, string $code, User $user, Model $account): string
    {
        $linked = $this->link($connection, $user, $account);

        $this->cache->put($this->redeemedKey($connection, $code), $linked->external_id, $this->ttl());

        return $this->linkedMessage();
    }

    protected function text(BotEvent $event): string
    {
        return match (true) {
            $event instanceof Command => $event->text(),
            $event instanceof MessageUpdated => $event->message()->text(),
            $event instanceof Message && ! $event->isScheduled() => $event->text(),
            default => '',
        };
    }

    /**
     * @param  Closure(PendingLink, Request): mixed  $view
     */
    public function viewUsing(Closure $view): void
    {
        $this->view = $view;
    }

    public function view(PendingLink $link, Request $request): mixed
    {
        if (! $this->view instanceof Closure) {
            throw new ConverseException('No account link view is registered. Register one with Converse::linkAccountView().');
        }

        return ($this->view)($link, $request);
    }

    public function linkedMessage(): string
    {
        return __('Your account is connected.');
    }

    public function expiredMessage(): string
    {
        return __('That link code is invalid or has expired. Please request a new one.');
    }

    public function conflictMessage(): string
    {
        return __('This chat account is already connected to a different account. Disconnect it before connecting another.');
    }

    protected function describe(string $connection, User $user): User
    {
        $driver = $this->registrar->connection($connection);

        if ($user->username() !== null || ! $driver instanceof SupportsGetUsers) {
            return $user;
        }

        $resolved = rescue(fn (): ?User => $driver->getUser($user->id()), report: false);

        return $resolved instanceof User && $resolved->id() === $user->id() ? $resolved : $user;
    }

    protected function codeUrl(string $connection, string $code): ?string
    {
        $driver = $this->registrar->connection($connection);

        return match (true) {
            $driver instanceof AuthorizesAccounts => route('converse.accounts.authorize', ['connection' => $connection]),
            $driver instanceof ProvidesDeepLinks => $driver->deepLink($code),
            default => null,
        };
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    protected function resolveAccount(array $payload): ?Model
    {
        $type = (string) ($payload['type'] ?? '');
        $class = Relation::getMorphedModel($type) ?? $type;
        $account = is_a($class, Model::class, true) ? $class::query()->find($payload['id'] ?? null) : null;

        return $account instanceof Model ? $account : null;
    }

    protected function pull(string $key): mixed
    {
        $store = $this->cache->getStore();
        $store = $store instanceof LockProvider ? $store : throw new UnsupportedCacheStoreException('The Converse cache store does not support locks.');

        return $store->lock($key.':claim', static::CLAIM_LOCK_SECONDS)->block(static::CLAIM_LOCK_SECONDS, function () use ($key): mixed {
            $payload = $this->cache->get($key);

            $this->cache->forget($key);

            return $payload;
        });
    }

    protected function ttl(): int
    {
        return max(60, (int) config('converse.accounts.ttl', 900));
    }

    protected function linkKey(string $token): string
    {
        return $this->cacheKey('account-link', null, $token);
    }

    protected function codeKey(string $connection, string $code): string
    {
        return $this->cacheKey('account-code', null, $connection, $code);
    }

    protected function redeemedKey(string $connection, string $code): string
    {
        return $this->cacheKey('account-code-redeemed', null, $connection, $code);
    }

    protected function requestKey(BotEvent $event): string
    {
        return $this->cacheKey('account-request', null, $event->thread()->encode(), $event->user()->id());
    }
}
