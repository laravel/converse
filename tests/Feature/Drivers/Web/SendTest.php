<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Converse\ConverseServiceProvider;
use Laravel\Converse\Exceptions\AgentException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Http\Controllers\Web\SendController;
use Laravel\Converse\Http\Controllers\WebhookController;
use Laravel\Converse\Http\Middleware\ExpectsJson;
use Laravel\Converse\Tests\Fixtures\MessageHandler;
use Laravel\Converse\Tests\Fixtures\SupportAgent;

beforeEach(function (): void {
    SupportAgent::fake(['Hello!']);
});

function webTurn(string $text = 'Hi there'): array
{
    return [
        'threadId' => 'thread-1',
        'runId' => 'run-1',
        'messages' => [['id' => 'm1', 'role' => 'user', 'content' => $text]],
    ];
}

/**
 * @return Collection<int, array<string, mixed>>
 */
function webFrames(TestResponse $response): Collection
{
    return collect(explode("\n\n", trim($response->streamedContent())))
        ->filter(fn (string $frame): bool => str_starts_with($frame, 'data: '))
        ->map(fn (string $frame): array => json_decode(substr($frame, 6), true, flags: JSON_THROW_ON_ERROR))
        ->values();
}

function reregisterWebRoutes(): void
{
    Route::setRoutes(new RouteCollection);

    new ConverseServiceProvider(app())->boot();

    Route::getRoutes()->refreshNameLookups();
}

it('streams an agent turn to the signed in user', function (): void {
    Converse::agent('support', SupportAgent::class)->connection('web');

    $response = $this->actingAs(new GenericUser(['id' => 1]))->post('/converse/support/web', webTurn());

    $response->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('text/event-stream')
        ->and(webFrames($response)->first())->toMatchArray(['type' => 'RUN_STARTED', 'threadId' => 'thread-1', 'runId' => 'run-1'])
        ->and(webFrames($response)->last())->toMatchArray(['type' => 'RUN_FINISHED', 'threadId' => 'thread-1', 'runId' => 'run-1'])
        ->and(webFrames($response)->where('type', 'TEXT_MESSAGE_CONTENT')->pluck('delta')->implode(''))->toBe('Hello!');

    SupportAgent::assertPrompted('Hi there');
});

it('resolves the agent from a closure', function (): void {
    Converse::agent('support', fn (): SupportAgent => new SupportAgent)->connection('web');

    $response = $this->actingAs(new GenericUser(['id' => 1]))->post('/converse/support/web', webTurn());

    expect(webFrames($response)->where('type', 'TEXT_MESSAGE_CONTENT')->pluck('delta')->implode(''))->toBe('Hello!');
});

it('fails loudly when the closure does not resolve an agent', function (): void {
    Converse::agent('support', fn (): stdClass => new stdClass)->connection('web');

    $this->withoutExceptionHandling()
        ->actingAs(new GenericUser(['id' => 1]))
        ->post('/converse/support/web', webTurn());
})->throws(AgentException::class, 'Bot [support] did not resolve a Laravel AI agent.');

it('rejects a guest through the auth middleware', function (): void {
    Converse::agent('support', SupportAgent::class)->connection('web');

    $this->postJson('/converse/support/web', webTurn())->assertUnauthorized();

    SupportAgent::assertNeverPrompted();
});

it('rejects a browser guest with a 401 rather than a redirect to login', function (): void {
    Converse::agent('support', SupportAgent::class)->connection('web');

    $this->post('/converse/support/web', webTurn(), ['Accept' => 'text/event-stream'])
        ->assertUnauthorized()
        ->assertJson(['message' => 'Unauthenticated.']);

    SupportAgent::assertNeverPrompted();
});

it('leaves a request that already expects json alone', function (): void {
    Converse::agent('support', SupportAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 1]))
        ->post('/converse/support/web', webTurn(), ['Accept' => 'application/json'])
        ->assertOk();

    expect(request()->header('Accept'))->toBe('application/json');
});

it('rejects a guest when the connection has no auth middleware', function (): void {
    config()->set('converse.connections.web.middleware', ['web']);

    reregisterWebRoutes();

    Converse::agent('support', SupportAgent::class)->connection('web');

    $this->post('/converse/support/web', webTurn())->assertUnauthorized();

    SupportAgent::assertNeverPrompted();
});

it('returns not found for an unregistered bot', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]))->post('/converse/missing/web', webTurn())->assertNotFound();
});

it('returns not found for a bot not bound to the web connection', function (): void {
    Converse::agent('support', SupportAgent::class)->connection('slack');

    $this->actingAs(new GenericUser(['id' => 1]))->post('/converse/support/web', webTurn())->assertNotFound();

    SupportAgent::assertNeverPrompted();
});

it('returns not found for a handler bot, which the web connection does not answer yet', function (): void {
    Converse::bot('support', MessageHandler::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 1]))->post('/converse/support/web', webTurn())->assertNotFound();
});

it('rejects a turn without a user message', function (): void {
    Converse::agent('support', SupportAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 1]))
        ->post('/converse/support/web', ['messages' => [['id' => 'm1', 'role' => 'assistant', 'content' => 'Hi']]])
        ->assertUnprocessable();

    SupportAgent::assertNeverPrompted();
});

it('registers a send route for every web connection ahead of the webhook', function (): void {
    config()->set('converse.connections.admin', ['driver' => 'web', 'middleware' => ['web']]);

    reregisterWebRoutes();

    $match = fn (string $uri): string => Route::getRoutes()->match(request()->create($uri, 'POST'))->getActionName();

    expect($match('/converse/support/web'))->toBe(SendController::class)
        ->and($match('/converse/support/admin'))->toBe(SendController::class)
        ->and($match('/converse/support/slack'))->toBe(WebhookController::class)
        ->and($match('/converse/support/webby'))->toBe(WebhookController::class)
        ->and(Route::getRoutes()->getByName('converse.admin.send')->gatherMiddleware())->toBe([ExpectsJson::class, 'web'])
        ->and(Route::getRoutes()->getByName('converse.web.send')->gatherMiddleware())->toBe([ExpectsJson::class, 'web', 'auth']);
});

it('leaves the webhook route unconstrained without web connections', function (): void {
    config()->set('converse.connections.web');

    reregisterWebRoutes();

    expect(Route::getRoutes()->getByName('converse.webhook')->wheres)->toBeEmpty()
        ->and(Route::getRoutes()->getByName('converse.web.send'))->toBeNull();
});
