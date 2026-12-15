<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Closure;
use Illuminate\Auth\AuthManager;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Laravel\Ai\Contracts\Agent;
use Laravel\Converse\Accounts\AccountLinker;
use Laravel\Converse\Accounts\LinkCode;
use Laravel\Converse\Accounts\PendingLink;
use Laravel\Converse\Ai\Toolset;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Contracts\Drivers\SupportsOpenDirectMessages;
use Laravel\Converse\Drivers\Web\ChatProps;
use Laravel\Converse\Drivers\Web\WebChat;
use Laravel\Converse\Drivers\Web\WebDriver;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Exceptions\BotNotRegisteredException;
use Laravel\Converse\Exceptions\ConverseException;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Exceptions\UnsupportedCapabilityException;
use Laravel\Converse\Models\LinkedAccount;
use Laravel\Converse\Testing\ConverseFake;

class BotRegistrar
{
    /**
     * @var Collection<string, Bot>
     */
    protected Collection $bots;

    protected ?ConverseFake $fake = null;

    /** @var (Closure(Request, string): ?object)|null */
    protected ?Closure $userResolver = null;

    public function __construct(protected ConverseManager $manager)
    {
        $this->bots = collect();
    }

    /**
     * @param  class-string  ...$handlers
     */
    public function bot(string $name, string ...$handlers): Bot
    {
        $bot = $this->bots->get($name);

        if (! $bot instanceof Bot) {
            return $this->bots[$name] = new Bot($name, ...$handlers);
        }

        if ($handlers !== [] && array_values($handlers) !== $bot->handlers()->all()) {
            throw InvalidBotException::alreadyRegistered($name);
        }

        return $bot;
    }

    /**
     * @param  class-string<Agent>|Closure  $agent
     */
    public function agent(string $name, string|Closure $agent): AgentBot
    {
        $bot = $this->bots->get($name);

        if (! $bot instanceof Bot) {
            return $this->bots[$name] = new AgentBot($name, $agent);
        }

        if (! $bot instanceof AgentBot || $agent !== $bot->agentResolver()) {
            throw InvalidBotException::alreadyRegistered($name);
        }

        return $bot;
    }

    /**
     * @param  Closure(Request, string): ?object  $callback
     */
    public function resolveUsersUsing(Closure $callback): void
    {
        $this->userResolver = $callback;
    }

    /** @internal */
    public function webUser(Request $request, WebDriver $driver): ?object
    {
        return $this->userResolver instanceof Closure
            ? ($this->userResolver)($request, $driver->connection())
            : (Container::getInstance()->make(AuthManager::class)->userResolver())($driver->options()->guard());
    }

    /** @internal */
    public function terminalUser(string $bot, string $connection, string $id): object
    {
        $auth = Container::getInstance()->make(AuthManager::class);
        $guard = $this->terminalGuard($bot) ?? $auth->getDefaultDriver();
        $config = config("auth.guards.{$guard}");

        if (! is_array($config)) {
            throw new ConverseException("Auth guard [{$guard}] is not defined.");
        }

        $user = $auth->createUserProvider(is_string($config['provider'] ?? null) ? $config['provider'] : null)?->retrieveById($id);

        if (! $user instanceof Authenticatable) {
            throw new ConverseException("User [{$id}] could not be found.");
        }

        if (! $this->userResolver instanceof Closure) {
            return $user;
        }

        $request = Request::create('/');

        $request->setUserResolver(fn (?string $name = null): ?Authenticatable => ($name ?? $auth->getDefaultDriver()) === $guard ? $user : null);

        return ($this->userResolver)($request, $connection)
            ?? throw new ConverseException("The user resolver did not resolve user [{$id}] for the [{$connection}] connection.");
    }

    protected function terminalGuard(string $bot): ?string
    {
        $connection = $this->get($bot)->getConnections()->first(WebDriver::isWebConnection(...));

        return $connection === null ? null : $this->webConnection($bot, $connection)->options()->guard();
    }

    /**
     * @param  Closure(PendingLink, Request): mixed  $view
     */
    public function linkAccountView(Closure $view): void
    {
        $this->accounts()->viewUsing($view);
    }

    public function linkCode(Model $account, string $connection): LinkCode
    {
        return $this->accounts()->code($account, $connection);
    }

    public function linkAccount(string $connection, User|string $user, Model $account): LinkedAccount
    {
        return $this->accounts()->link($connection, $user instanceof User ? $user : new User($user), $account);
    }

    public function unlinkAccount(string $connection, User|string $user): bool
    {
        return $this->accounts()->unlink($connection, $user instanceof User ? $user : new User($user));
    }

    public function linkedAccount(string $connection, User|string $user): ?Model
    {
        return $this->accounts()->account($connection, $user instanceof User ? $user : new User($user));
    }

    protected function accounts(): AccountLinker
    {
        return Container::getInstance()->make(AccountLinker::class);
    }

    public function chat(string $bot, bool $new = false, ?string $connection = null, ?string $thread = null): ChatProps
    {
        if ($thread === null) {
            return Container::getInstance()->make(WebChat::class)->for($this->get($bot), $new, $connection);
        }

        if ($new) {
            throw new ConverseException('A chat may not open a new thread and an existing thread at once.');
        }

        return Container::getInstance()->make(WebChat::class)->forThread($this->get($bot), $thread, $connection);
    }

    /**
     * @return LazyCollection<int, Thread>
     */
    public function chats(string $bot, ?string $connection = null): LazyCollection
    {
        return Container::getInstance()->make(WebChat::class)->threads($this->get($bot), $connection);
    }

    public function has(string $name): bool
    {
        return $this->bots->has($name);
    }

    public function get(string $name): Bot
    {
        return $this->bots[$name] ?? throw new BotNotRegisteredException("Bot [{$name}] is not registered.");
    }

    /**
     * @return Collection<string, Bot>
     */
    public function bots(): Collection
    {
        return $this->bots;
    }

    public function tools(): Toolset
    {
        return Toolset::everything();
    }

    /** @internal */
    public function webConnection(string $bot, ?string $connection = null): WebDriver
    {
        $name = $connection ?? $this->get($bot)->getConnections()->first(WebDriver::isWebConnection(...));

        if ($name === null) {
            throw new InvalidBotException("Bot [{$bot}] has no web connection.");
        }

        $this->get($bot)->ensureHasConnection($name);

        $driver = $this->manager->instance($name);

        if (! $driver instanceof WebDriver) {
            throw new InvalidBotException("Bot [{$bot}] has no web connection named [{$name}].");
        }

        return $driver;
    }

    public function connection(string $name, ?string $bot = null): Driver
    {
        if ($bot !== null) {
            $this->get($bot)->ensureHasConnection($name);
        }

        return $this->fake ?? $this->manager->instance($name);
    }

    public function extend(string $driver, Closure $callback): void
    {
        $this->manager->extend($driver, $callback);
    }

    public function fake(): ConverseFake
    {
        return $this->fake ??= new ConverseFake;
    }

    public function directMessage(string $connection, User|string $recipient, ?string $bot = null): Thread
    {
        $driver = $this->connection($connection, $bot);

        if (! $driver instanceof SupportsOpenDirectMessages) {
            throw UnsupportedCapabilityException::for($connection, Capability::OpenDirectMessage);
        }

        $user = $recipient instanceof User ? $recipient : new User($recipient);
        $resolved = $driver->openDirectMessage($user->id());

        return new Thread($connection, $resolved->channel()->id(), $resolved->id(), $user, directMessage: true, bot: $bot);
    }

    public function incoming(string $bot, BotEvent $event): void
    {
        $registered = $this->get($bot);

        $registered->ensureHasConnection($event->thread()->connection());

        Container::getInstance()->make(ConcurrencyManager::class)->dispatch($registered, $event);
    }
}
