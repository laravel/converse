<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\ConverseServiceProvider;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\TestCase;
use Laravel\Converse\Thread;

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
