<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\AgentUserInteraction\AgentUserInteraction;
use Laravel\Ai\AgentUserInteraction\Chat;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Files\File as AiFile;
use Laravel\Converse\Ai\AgentTurn;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\ConverseServiceProvider;
use Laravel\Converse\Drivers\Github\GithubDriver;
use Laravel\Converse\Exceptions\RateLimitedException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\RunWebTurn;
use Laravel\Converse\Models\ThreadEvent;
use Laravel\Converse\Runs\RunWriters;
use Laravel\Converse\Tests\TestCase;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

pest()->extend(TestCase::class)->in('Feature', 'Unit');

function threadId(string $connection = 'slack', string $channel = 'C1', ?string $thread = null): Thread
{
    return new Thread($connection, $channel, $thread);
}

function webThread(int $user = 7, string $bot = 'support'): Thread
{
    return new Thread('web', GenericUser::class.':'.$user, 'thread-1', directMessage: true, bot: $bot);
}

function bindConnection(Driver $driver, string $connection): void
{
    config()->set("converse.connections.{$connection}", ['driver' => $connection]);

    Converse::extend($connection, fn (): Driver => $driver);
}

/**
 * @return array<string, mixed>
 */
function payload(string $name): array
{
    return File::json(__DIR__."/Fixtures/{$name}.json");
}

function githubPrivateKey(): string
{
    static $privateKey = null;

    if ($privateKey === null) {
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $privateKey);
    }

    return $privateKey;
}

function githubPublicKey(): string
{
    return openssl_pkey_get_details(openssl_pkey_get_private(githubPrivateKey()))['key'];
}

/**
 * @param  array<string, mixed>  $config
 */
function githubApp(array $config = []): GithubDriver
{
    return new GithubDriver(['name' => 'github', 'driver' => 'github', 'app_id' => '12345', 'private_key' => githubPrivateKey(), ...$config]);
}

function rateLimited(int $retryAfter): RateLimitedException
{
    return new RateLimitedException('Slack API call [chat.postMessage] failed with status [429] and error [ratelimited].', new ClientResponse(new Response(429)), $retryAfter);
}

/**
 * @param  array<string, mixed>  $responses
 */
function githubFake(array $responses = []): void
{
    Http::fake([
        '*/app' => Http::response(['slug' => 'converse']),
        '*/app/installations?per_page=1' => Http::response([['id' => 678]]),
        '*/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test']),
        '*/repos/*/installation' => Http::response(['id' => 678]),
        ...$responses,
    ]);
}

/**
 * @return Collection<int, ClientRequest>
 */
function githubRequests(): Collection
{
    return collect(Http::recorded())
        ->map(fn (array $exchange): ClientRequest => $exchange[0])
        ->reject(fn (ClientRequest $request): bool => str_contains($request->url(), 'api.github.com/app') || str_ends_with($request->url(), '/installation'))
        ->values();
}

function signedSlackRequest(string $content, ?string $secret = 'secret', ?int $timestamp = null): Request
{
    $timestamp ??= time();

    $request = Request::create('/converse/demo', 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
    ], $content);

    $request->headers->set('X-Slack-Request-Timestamp', (string) $timestamp);
    $request->headers->set('X-Slack-Signature', 'v0='.hash_hmac('sha256', "v0:{$timestamp}:{$content}", (string) $secret));

    return $request;
}

/**
 * @return array<string, mixed>
 */
function slackAction(string $actionId, string $token, string $user = 'U123'): array
{
    return ['payload' => (string) json_encode([
        'type' => 'block_actions',
        'user' => ['id' => $user],
        'channel' => ['id' => 'C123'],
        'message' => ['ts' => '1700000000.000500', 'thread_ts' => '1700000000.000100'],
        'actions' => [['type' => 'button', 'action_id' => $actionId, 'value' => $token, 'action_ts' => '1700000001.000000']],
    ])];
}

function slackRequests(string $method): Collection
{
    return collect(Http::recorded())
        ->map(fn (array $exchange) => $exchange[0])
        ->filter(fn ($request): bool => str_contains($request->url(), $method))
        ->values();
}

function slackApprovalCardToken(): string
{
    $blocks = (array) slackRequests('chat.postMessage')
        ->first(fn ($request): bool => isset($request['blocks']))['blocks'];

    return (string) collect($blocks)->firstWhere('type', 'actions')['elements'][0]['value'];
}

function slackApprovalRequest(): string
{
    [$mention] = iterator_to_array(Converse::connection('slack')->events(payload('slack/app_mention')));

    Converse::incoming('support', $mention);

    return slackApprovalCardToken();
}

/**
 * @param  array<int, string>  $skipped
 * @return array<string, mixed>
 */
function eventApi(object $object, array $skipped = []): array
{
    return collect(new ReflectionClass($object)->getMethods(ReflectionMethod::IS_PUBLIC))
        ->reject(fn (ReflectionMethod $method): bool => $method->isStatic()
            || $method->isConstructor()
            || $method->getNumberOfRequiredParameters() > 0
            || str_starts_with($method->getName(), 'with')
            || in_array($method->getName(), $skipped, true))
        ->mapWithKeys(fn (ReflectionMethod $method): array => [
            $method->getName() => normalizeApiValue($object->{$method->getName()}()),
        ])
        ->sortKeys()
        ->all();
}

function normalizeApiValue(mixed $value): mixed
{
    return match (true) {
        $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s.u'),
        $value instanceof Arrayable => normalizeApiValue($value->toArray()),
        is_array($value) => array_map(normalizeApiValue(...), $value),
        default => $value,
    };
}

function reregisterWebRoutes(): void
{
    Route::setRoutes(new RouteCollection);

    new ConverseServiceProvider(app())->boot();

    Route::getRoutes()->refreshNameLookups();
}

/**
 * @param  string|list<array<string, mixed>>  $content
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function webTurnPayload(string|array $content = 'Hi there', string $messageId = 'm1', ?string $threadId = 'thread-1', array $extra = []): array
{
    return array_merge([
        'threadId' => $threadId,
        'messages' => [['id' => $messageId, 'role' => 'user', 'content' => $content]],
    ], $extra);
}

function pngBytes(): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
}

/**
 * @return array<string, mixed>
 */
function webImagePart(?string $contents = null): array
{
    return ['type' => 'image', 'source' => ['type' => 'data', 'value' => base64_encode($contents ?? pngBytes()), 'mimeType' => 'image/png']];
}

function pngUpload(string $name = 'receipt.png', ?string $contents = null): UploadedFile
{
    $path = (string) tempnam(sys_get_temp_dir(), 'upload');

    file_put_contents($path, $contents ?? pngBytes());

    return new UploadedFile($path, $name, test: true);
}

function postWebTurn(string $text = 'Hi there', string $bot = 'support', string $messageId = 'm1', ?string $threadId = 'thread-1'): TestResponse
{
    return test()->postJson("/converse/{$bot}/web", webTurnPayload($text, $messageId, $threadId));
}

function agentChatInput(string $text = 'Hi there'): Chat
{
    return AgentUserInteraction::chat(webTurnPayload($text, extra: ['runId' => 'run-1']));
}

/**
 * @param  Collection<int, AiFile>  $attachments
 */
function webAgentTurn(Agent $agent, ?Chat $input = null, ?Thread $thread = null, string $runId = 'run-1', ?object $participant = null, Collection $attachments = new Collection): AgentTurn
{
    return new AgentTurn(
        agent: $agent,
        input: $input ?? agentChatInput(),
        thread: $thread ?? webThread(),
        runId: $runId,
        participant: $participant ?? new GenericUser(['id' => 7]),
        writers: app(RunWriters::class),
        context: app(ThreadContext::class),
        attachments: $attachments,
    );
}

function workQueuedWebTurns(): void
{
    Queue::pushed(RunWebTurn::class)->each(fn (RunWebTurn $job) => app()->call([unserialize(serialize($job)), 'handle']));
}

/**
 * @return list<array<string, mixed>>
 */
function threadEventPayloads(): array
{
    return ThreadEvent::query()->orderBy('sequence')->pluck('payload')->all();
}

/**
 * @return list<string>
 */
function threadEventTypes(): array
{
    return collect(threadEventPayloads())->pluck('type')->all();
}

/**
 * @return list<string>
 */
function runTextDeltas(): array
{
    return collect(threadEventPayloads())->where('type', 'TEXT_MESSAGE_CONTENT')->pluck('delta')->all();
}

/**
 * @return list<string>
 */
function serverSentFrames(TestResponse $response): array
{
    return explode("\n\n", trim($response->streamedContent()));
}

/**
 * @return array{events: list<array{id: string, payload: array<string, mixed>}>, end: array<string, mixed>}
 */
function serverSentEvents(TestResponse $response): array
{
    $frames = collect(serverSentFrames($response))->reject(fn (string $frame): bool => str_starts_with($frame, ':'))->values();
    $end = $frames->pop() ?? '';

    expect($end)->toStartWith("event: converse-stream-end\n", 'The stream did not end with a converse-stream-end event.')
        ->and($frames->filter(fn (string $frame): bool => str_starts_with($frame, 'event: '))->all())->toBe([], 'The stream sent a named event before its end.');

    return [
        'events' => $frames->map(fn (string $frame): array => ['id' => Str::between($frame, 'id: ', "\n"), 'payload' => serverSentData($frame)])->all(),
        'end' => serverSentData($end),
    ];
}

/**
 * @return array<string, mixed>
 */
function serverSentData(string $frame): array
{
    return json_decode(Str::after($frame, 'data: '), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * @return Collection<int, array<string, mixed>>
 */
function streamFrames(TestResponse $response): Collection
{
    return collect(serverSentEvents($response)['events'])->pluck('payload');
}

/**
 * @param  class-string<Agent>  $agent
 */
function storePausedToolCall(string $agent, ?DateTimeInterface $at = null): void
{
    $at ??= now();

    DB::table('agent_conversation_messages')->insert([
        'id' => (string) Str::uuid7(),
        'conversation_id' => DB::table('agent_conversations')->value('id'),
        'agent' => $agent,
        'role' => 'assistant',
        'content' => '',
        'attachments' => '[]',
        'steps' => json_encode([['content' => '', 'tool_calls' => [[
            'id' => 'tool-1',
            'name' => 'deleteDeployment',
            'arguments' => ['deployment' => 'production'],
            'approval_reason' => 'Deletes the production deployment.',
        ]]]]),
        'usage' => '{}',
        'meta' => '{}',
        'status' => 'paused',
        'created_at' => $at,
        'updated_at' => $at,
    ]);
}

function storeWebSearchAnswer(string $answer = 'Hello!'): void
{
    DB::table('agent_conversation_messages')->where('role', 'assistant')->where('content', $answer)->update([
        'steps' => json_encode([[
            'reasoning' => 'Searching the docs.',
            'content' => 'Laravel 13 is out.',
            'tool_calls' => [],
            'provider_tool_calls' => [
                ['id' => 'srvtoolu_1', 'type' => 'server_tool_use', 'data' => ['name' => 'web_search', 'input' => ['query' => 'laravel 13']]],
                ['id' => 'srvtoolu_1', 'type' => 'web_search_tool_result', 'data' => ['content' => [['url' => 'https://laravel.com/docs/13.x']]]],
            ],
        ]]),
        'usage' => json_encode(['input_tokens' => 120, 'output_tokens' => 30, 'cache_read_input_tokens' => 100, 'cache_write_input_tokens' => null, 'reasoning_tokens' => null]),
        'meta' => json_encode(['provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'citations' => [
            ['url' => 'https://laravel.com/docs/13.x', 'title' => 'Laravel 13', 'start_index' => null, 'end_index' => null],
            ['url' => 'https://laravel-news.com', 'title' => null, 'start_index' => 0, 'end_index' => 4],
        ]]),
    ]);
}

/**
 * @return list<array<string, mixed>>
 */
function webSearchAnswerParts(): array
{
    return [
        ['type' => 'reasoning', 'text' => 'Searching the docs.'],
        ['type' => 'custom', 'name' => 'provider-tool', 'value' => ['provider' => 'anthropic', 'itemId' => 'srvtoolu_1', 'type' => 'server_tool_use', 'data' => ['name' => 'web_search', 'input' => ['query' => 'laravel 13']], 'status' => 'completed']],
        ['type' => 'custom', 'name' => 'provider-tool', 'value' => ['provider' => 'anthropic', 'itemId' => 'srvtoolu_1', 'type' => 'web_search_tool_result', 'data' => ['content' => [['url' => 'https://laravel.com/docs/13.x']]], 'status' => 'result_received']],
        ['type' => 'text', 'text' => 'Laravel 13 is out.'],
        ['type' => 'custom', 'name' => 'citation', 'value' => ['url' => 'https://laravel.com/docs/13.x', 'title' => 'Laravel 13']],
        ['type' => 'custom', 'name' => 'citation', 'value' => ['url' => 'https://laravel-news.com']],
    ];
}

/**
 * @return array<string, int|string>
 */
function webSearchAnswerUsage(): array
{
    return [
        'provider' => 'anthropic',
        'model' => 'claude-opus-5-5',
        'inputTokens' => 120,
        'outputTokens' => 30,
        'totalTokens' => 150,
        'cachedInputTokens' => 100,
    ];
}
