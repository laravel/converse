<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Teams;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Concerns\BuildsCacheKeys;
use Laravel\Converse\Contracts\Drivers\ProvidesSetup;
use Laravel\Converse\Contracts\Drivers\ReceivesWebhooks;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteMessages;
use Laravel\Converse\Contracts\Drivers\SupportsEditMessages;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateStatuses;
use Laravel\Converse\Drivers\Concerns\RetriesRateLimits;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Drivers\Teams\Concerns\ConfiguresTeamsBot;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

class TeamsDriver extends Driver implements ProvidesSetup, ReceivesWebhooks, SupportsDeleteMessages, SupportsEditMessages, SupportsUpdateStatuses
{
    use BuildsCacheKeys;
    use ConfiguresTeamsBot;
    use RetriesRateLimits;

    /** @see https://learn.microsoft.com/en-us/azure/bot-service/rest-api/bot-framework-rest-connector-authentication#connector-to-bot */
    protected const string OPENID_CONFIGURATION = 'https://login.botframework.com/v1/.well-known/openidconfiguration';

    protected const string ISSUER = 'https://api.botframework.com';

    protected const string SCOPE = 'https://api.botframework.com/.default';

    protected const string MULTI_TENANT = 'botframework.com';

    protected const string CHANNEL = 'msteams';

    /** @see https://learn.microsoft.com/en-us/azure/bot-service/rest-api/bot-framework-rest-connector-api-reference#base-uri */
    protected const string GLOBAL_SERVICE_URL = 'https://smba.trafficmanager.net/teams/';

    protected const int CLOCK_SKEW = 300;

    protected const int KEYS_TTL = 3600;

    protected const int KEYS_REFRESH_INTERVAL = 300;

    protected const int SERVICE_URL_TTL = 2592000;

    protected const string THREAD_SEPARATOR = ';messageid=';

    protected const string MENTION = '/<at id="([^"]+)">(.*?)<\/at>/s';

    public function verify(Request $request): bool
    {
        $token = (string) $request->bearerToken();
        $clientId = $this->token('client_id');

        if ($token === '' || $clientId === '' || $request->json('channelId') !== static::CHANNEL || ! $this->allowsTenant($this->tenantOf((array) $request->json()->all()))) {
            return false;
        }

        $claims = $this->verifiedClaims($token, static::CHANNEL);
        $now = CarbonImmutable::now()->getTimestamp();

        return $claims !== null
            && ($claims['iss'] ?? null) === static::ISSUER
            && ($claims['aud'] ?? null) === $clientId
            && (int) ($claims['exp'] ?? 0) + static::CLOCK_SKEW >= $now
            && (int) ($claims['nbf'] ?? 0) - static::CLOCK_SKEW <= $now
            && Str::rtrim((string) (array_change_key_case($claims)['serviceurl'] ?? ''), '/') === Str::rtrim((string) $request->json('serviceUrl', ''), '/');
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function tenantOf(array $activity): ?string
    {
        $tenant = data_get($activity, 'conversation.tenantId') ?? data_get($activity, 'channelData.tenant.id');

        return is_string($tenant) && $tenant !== '' ? $tenant : null;
    }

    protected function allowsTenant(?string $tenant): bool
    {
        $configured = $this->tenant();

        return $configured === static::MULTI_TENANT || Str::lower((string) $tenant) === Str::lower($configured);
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function verifiedClaims(string $token, string $channel): ?array
    {
        $segments = explode('.', $token);

        if (count($segments) !== 3) {
            return null;
        }

        [$header, $payload, $signature] = $segments;
        $headers = json_decode(static::base64UrlDecode($header), true);
        $claims = json_decode(static::base64UrlDecode($payload), true);

        if (! is_array($headers) || ! is_array($claims) || ($headers['alg'] ?? null) !== 'RS256') {
            return null;
        }

        $key = $this->signingKey((string) ($headers['kid'] ?? ''), $channel);

        return $key !== null && openssl_verify($header.'.'.$payload, static::base64UrlDecode($signature), $key, OPENSSL_ALGO_SHA256) === 1
            ? $claims
            : null;
    }

    protected function signingKey(string $kid, string $channel): ?string
    {
        $find = fn (array $keys): mixed => collect($keys)->first(fn (mixed $key): bool => is_array($key) && ($key['kid'] ?? null) === $kid);
        $key = $find($this->signingKeys()) ?? ($this->refreshesSigningKeys() ? $find($this->signingKeys()) : null);
        $certificate = data_get($key, 'x5c.0');
        $endorsements = data_get($key, 'endorsements');

        if (! is_string($certificate) || ! is_array($endorsements) || ! in_array($channel, $endorsements, true)) {
            return null;
        }

        return "-----BEGIN CERTIFICATE-----\n".chunk_split($certificate, 64, "\n")."-----END CERTIFICATE-----\n";
    }

    /**
     * @return array<int, mixed>
     */
    protected function signingKeys(): array
    {
        return $this->cache()->remember(
            $this->signingKeysCacheKey(),
            static::KEYS_TTL,
            function (): array {
                $jwks = (string) $this->http()->get(static::OPENID_CONFIGURATION)->throw()->json('jwks_uri', '');

                return $jwks === '' ? [] : (array) $this->http()->get($jwks)->throw()->json('keys', []);
            },
        );
    }

    protected function refreshesSigningKeys(): bool
    {
        if (! $this->cache()->add($this->cacheKey('teams-signing-keys-refreshed', null, static::OPENID_CONFIGURATION), true, static::KEYS_REFRESH_INTERVAL)) {
            return false;
        }

        return $this->cache()->forget($this->signingKeysCacheKey());
    }

    protected function signingKeysCacheKey(): string
    {
        return $this->cacheKey('teams-signing-keys', null, static::OPENID_CONFIGURATION);
    }

    protected function http(): PendingRequest
    {
        return Http::timeout(static::API_TIMEOUT)->setHandler($this->handler());
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|Action>
     */
    public function events(array $payload): iterable
    {
        if (($payload['type'] ?? null) !== 'message' || ! isset($payload['conversation']['id'])) {
            return;
        }

        $thread = $this->thread($payload);

        $this->rememberServiceUrl($thread, (string) ($payload['serviceUrl'] ?? ''));

        $value = $payload['value'] ?? null;

        if (is_array($value) && isset($value[AdaptiveCardRenderer::ACTION_KEY])) {
            yield $this->actionEvent($payload, $thread, $value);

            return;
        }

        $text = $this->text($payload);

        if ($text === '') {
            return;
        }

        yield Message::make(
            thread: $thread,
            text: $text,
            user: $this->user($payload),
            sentAt: CarbonImmutable::parse((string) ($payload['timestamp'] ?? 'now'), 'UTC'),
        )->withMention($this->isMention($payload))
            ->withDirectMessage($thread->isDirectMessage())
            ->withId(isset($payload['id']) ? (string) $payload['id'] : null)
            ->withEventId(isset($payload['id']) ? (string) $payload['id'] : null);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $value
     */
    protected function actionEvent(array $payload, Thread $thread, array $value): Action
    {
        $select = $value[AdaptiveCardRenderer::SELECT_KEY] ?? null;
        $selected = is_string($select) ? $value[$select] ?? null : $value[AdaptiveCardRenderer::VALUE_KEY] ?? null;

        return new Action(
            thread: $thread,
            actionId: (string) $value[AdaptiveCardRenderer::ACTION_KEY],
            user: $this->user($payload),
            value: is_scalar($selected) ? (string) $selected : null,
            messageId: isset($payload['replyToId']) ? (string) $payload['replyToId'] : null,
            eventId: isset($payload['id']) ? (string) $payload['id'] : null,
            raw: $payload,
            isDirectMessage: $thread->isDirectMessage(),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function thread(array $payload): Thread
    {
        $conversation = (string) $payload['conversation']['id'];
        $root = Str::contains($conversation, static::THREAD_SEPARATOR) ? Str::after($conversation, static::THREAD_SEPARATOR) : null;

        return new Thread(
            $this->connection(),
            Str::before($conversation, static::THREAD_SEPARATOR),
            $root === '' ? null : $root,
            directMessage: data_get($payload, 'conversation.conversationType') === 'personal',
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function user(array $payload): User
    {
        $from = (array) ($payload['from'] ?? []);
        $id = (string) ($from['id'] ?? '');

        return new User(
            id: (string) ($from['aadObjectId'] ?? $id),
            name: isset($from['name']) ? (string) $from['name'] : null,
            isBot: Str::startsWith($id, '28:') || ($from['role'] ?? null) === 'bot',
            isSelf: $id !== '' && $id === ($payload['recipient']['id'] ?? null),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function text(array $payload): string
    {
        $text = (string) ($payload['text'] ?? '');

        foreach ($this->botMentions($payload) as $mention) {
            $text = str_replace((string) ($mention['text'] ?? ''), '', $text);
        }

        return trim(html_entity_decode((string) preg_replace('/<at>(.*?)<\/at>/s', '@$1', $text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function isMention(array $payload): bool
    {
        return $this->botMentions($payload) !== [];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, array<string, mixed>>
     */
    protected function botMentions(array $payload): array
    {
        $bot = $payload['recipient']['id'] ?? null;

        return array_values(array_filter(
            (array) ($payload['entities'] ?? []),
            fn (mixed $entity): bool => is_array($entity)
                && ($entity['type'] ?? null) === 'mention'
                && $bot !== null
                && data_get($entity, 'mentioned.id') === $bot,
        ));
    }

    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        return $this->forThread($thread, function () use ($thread, $content): SentMessage {
            $result = $this->api('POST', $thread, $this->activity($content));

            return new SentMessage($thread, (string) ($result['id'] ?? ''), $result);
        });
    }

    public function editMessage(Thread $thread, string $messageId, Card|Markdown|string $content): SentMessage
    {
        return $this->forThread($thread, function () use ($thread, $messageId, $content): SentMessage {
            $result = $this->api('PUT', $thread, ['id' => $messageId, ...$this->activity($content)], $messageId);

            return new SentMessage($thread, $messageId, $result);
        });
    }

    public function deleteMessage(Thread $thread, string $messageId): void
    {
        $this->api('DELETE', $thread, activityId: $messageId);
    }

    public function updateStatus(Thread $thread, ThreadStatus|string|null $status = null): void
    {
        if ($status === ThreadStatus::Idle) {
            return;
        }

        $this->api('POST', $thread, ['type' => 'typing']);
    }

    public function mention(User|string $user): Markdown
    {
        $id = $this->userId($user);
        $name = $user instanceof User ? $user->name() ?? $id : $id;

        return Markdown::make('<at id="'.e($id).'">'.e($name).'</at>');
    }

    /**
     * @return array<string, mixed>
     */
    protected function activity(Card|Markdown|string $content): array
    {
        if ($content instanceof Card) {
            return [
                'type' => 'message',
                'summary' => $content->fallbackText(),
                'attachments' => [['contentType' => AdaptiveCardRenderer::CONTENT_TYPE, 'content' => AdaptiveCardRenderer::render($content)]],
            ];
        }

        $entities = [];

        $text = (string) preg_replace_callback(static::MENTION, function (array $match) use (&$entities): string {
            $mention = '<at>'.$match[2].'</at>';
            $entities[] = ['type' => 'mention', 'text' => $mention, 'mentioned' => ['id' => html_entity_decode($match[1]), 'name' => html_entity_decode($match[2])]];

            return $mention;
        }, (string) $content);

        return Arr::whereNotNull([
            'type' => 'message',
            'textFormat' => $content instanceof Markdown ? 'markdown' : 'plain',
            'text' => $text,
            'entities' => $entities === [] ? null : $entities,
        ]);
    }

    protected function activitiesPath(Thread $thread, ?string $activityId = null): string
    {
        $conversation = $thread->channel()->id().($thread->id() === null ? '' : static::THREAD_SEPARATOR.$thread->id());

        return 'v3/conversations/'.rawurlencode($conversation).'/activities'.($activityId === null ? '' : '/'.rawurlencode($activityId));
    }

    protected function rememberServiceUrl(Thread $thread, string $serviceUrl): void
    {
        if ($serviceUrl !== '') {
            $this->cache()->put($this->serviceUrlCacheKey($thread), $serviceUrl, static::SERVICE_URL_TTL);
        }
    }

    protected function serviceUrl(Thread $thread): string
    {
        $serviceUrl = $this->cache()->get($this->serviceUrlCacheKey($thread));

        return Str::finish(is_string($serviceUrl) ? $serviceUrl : (string) ($this->config['service_url'] ?? static::GLOBAL_SERVICE_URL), '/');
    }

    protected function serviceUrlCacheKey(Thread $thread): string
    {
        return $this->cacheKey('teams-service-url', null, $this->connection(), $this->token('client_id'), $thread->channel()->id());
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function api(string $method, Thread $thread, array $payload = [], ?string $activityId = null, bool $retry = true): array
    {
        $path = $this->activitiesPath($thread, $activityId);
        $url = $this->serviceUrl($thread).$path;

        try {
            $response = Http::withToken($this->accessToken())
                ->timeout(static::API_TIMEOUT)
                ->setHandler($this->handler())
                ->retry(2, $this->rateLimitWait(...), $this->waitsOutRateLimit(...))
                ->send($method, $url, $payload === [] ? [] : ['json' => $payload])
                ->throw();
        } catch (RequestException $requestException) {
            if ($retry && $requestException->response->unauthorized()) {
                $this->cache()->forget($this->accessTokenCacheKey());

                return $this->api($method, $thread, $payload, $activityId, false);
            }

            throw $this->rejected($method, $path, $requestException);
        }

        return (array) $response->json();
    }

    protected function accessToken(): string
    {
        $key = $this->accessTokenCacheKey();
        $cached = $this->cache()->get($key);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        try {
            $response = Http::asForm()
                ->timeout(static::API_TIMEOUT)
                ->post('https://login.microsoftonline.com/'.rawurlencode($this->tenant()).'/oauth2/v2.0/token', [
                    'grant_type' => 'client_credentials',
                    'client_id' => $this->token('client_id'),
                    'client_secret' => $this->token('client_secret'),
                    'scope' => static::SCOPE,
                ])
                ->throw();
        } catch (RequestException $requestException) {
            throw new DriverRequestException(sprintf(
                'Microsoft Entra did not issue a Teams bot token, status [%d] and error [%s]. Check the [client_id], [client_secret], and [tenant_id] connection options.',
                $requestException->response->status(),
                (string) $requestException->response->json('error', 'unknown error'),
            ), $requestException->response);
        }

        $token = (string) $response->json('access_token', '');

        if ($token === '') {
            throw new DriverException('Microsoft Entra did not issue a Teams bot token.');
        }

        $this->cache()->put($key, $token, max(60, (int) $response->json('expires_in', 3600) - static::CLOCK_SKEW));

        return $token;
    }

    protected function accessTokenCacheKey(): string
    {
        return $this->cacheKey('teams-token', null, $this->connection(), $this->token('client_id'), $this->tenant());
    }

    protected function tenant(): string
    {
        $tenant = $this->token('tenant_id');

        return $tenant === '' ? static::MULTI_TENANT : $tenant;
    }

    protected function rejected(string $method, string $path, RequestException $requestException): DriverRequestException
    {
        return $this->requestFailed(sprintf(
            'Teams API call [%s %s] failed with status [%d] and error [%s].',
            $method,
            $path,
            $requestException->response->status(),
            (string) $requestException->response->json('error.message', 'unknown error'),
        ), $requestException->response);
    }

    /** @see https://learn.microsoft.com/en-us/microsoftteams/platform/bots/how-to/rate-limit */
    protected function rateLimitDelay(Response $response): ?int
    {
        return $response->tooManyRequests() ? static::retryAfterHeader($response) ?? static::RATE_LIMIT_FALLBACK : null;
    }

    protected function cache(): Repository
    {
        return Cache::store(config('converse.cache.store'));
    }

    protected static function base64UrlDecode(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }
}
