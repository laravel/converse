<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Drivers\Web\WebTranscript;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Exceptions\AgentException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Http\Controllers\Web\WebChatController;
use Laravel\Converse\Http\Controllers\WebhookController;
use Laravel\Converse\Http\Middleware\PrefersJsonResponses;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Models\RunEvent;
use Laravel\Converse\RunState;
use Laravel\Converse\Storage\DatabaseRunStore;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;
use Laravel\Converse\Thread;

beforeEach(function (): void {
    PersistentMemoryAgent::fake(['Hello!']);
});

function webTurn(string $text = 'Hi there', ?string $threadId = 'thread-1'): array
{
    return [
        'threadId' => $threadId,
        'runId' => 'run-1',
        'messages' => [['id' => 'm1', 'role' => 'user', 'content' => $text]],
    ];
}

/**
 * @return Collection<int, array<string, mixed>>
 */
function webFrames(TestResponse $response): Collection
{
    return streamFrames(test()->get("/converse/support/web/{$response->json('threadId')}/stream?run={$response->json('runId')}&after={$response->json('cursor')}"));
}

/**
 * @return Collection<int, array<string, mixed>>
 */
function streamFrames(TestResponse $stream): Collection
{
    return collect(explode("\n\n", trim($stream->streamedContent())))
        ->reject(fn (string $chunk): bool => str_contains($chunk, 'event: converse-stream-end'))
        ->map(fn (string $chunk): array => json_decode(Str::after($chunk, 'data: '), true, flags: JSON_THROW_ON_ERROR))
        ->values();
}

it('streams an agent turn to the signed in user', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $response = $this->actingAs(new GenericUser(['id' => 1]))->post('/converse/support/web', webTurn());

    $response->assertAccepted()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson(['threadId' => 'thread-1', 'runId' => Run::query()->sole()->id, 'cursor' => 3]);

    expect(webFrames($response)->first())->toMatchArray(['type' => 'RUN_STARTED', 'threadId' => 'thread-1'])
        ->and(webFrames($response)->first()['runId'])->not->toBe('run-1')->toBe(Run::query()->sole()->id)
        ->and(webFrames($response)->last())->toMatchArray(['type' => 'RUN_FINISHED', 'threadId' => 'thread-1'])
        ->and(webFrames($response)->where('type', 'TEXT_MESSAGE_CONTENT')->pluck('delta')->implode(''))->toBe('Hello!');

    PersistentMemoryAgent::assertPrompted('Hi there');
});

it('has no newest user message on an agent thread without a conversation', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    expect(app(WebTranscript::class)->newestUserMessageId(webThread()))->toBeNull();
});

it('resolves the agent from a closure', function (): void {
    Converse::agent('support', fn (): PersistentMemoryAgent => new PersistentMemoryAgent)->connection('web');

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
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->postJson('/converse/support/web', webTurn())->assertUnauthorized();

    PersistentMemoryAgent::assertNeverPrompted();
});

it('rejects a browser guest with a 401 rather than a redirect to login', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->post('/converse/support/web', webTurn(), ['Accept' => 'text/event-stream'])
        ->assertUnauthorized()
        ->assertJson(['message' => 'Unauthenticated.']);

    PersistentMemoryAgent::assertNeverPrompted();
});

it('leaves a request that already expects json alone', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 1]))
        ->post('/converse/support/web', webTurn(), ['Accept' => 'application/json'])
        ->assertAccepted();

    expect(request()->header('Accept'))->toBe('application/json');
});

it('rejects a guest when the connection has no auth middleware', function (): void {
    config()->set('converse.connections.web.middleware', ['web']);

    reregisterWebRoutes();

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->post('/converse/support/web', webTurn())->assertUnauthorized();

    PersistentMemoryAgent::assertNeverPrompted();
});

it('returns not found for an unregistered bot', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]))->post('/converse/missing/web', webTurn())->assertNotFound();
});

it('returns not found for a bot not bound to the web connection', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('slack');

    $this->actingAs(new GenericUser(['id' => 1]))->post('/converse/support/web', webTurn())->assertNotFound();

    PersistentMemoryAgent::assertNeverPrompted();
});

it('rejects a turn without a user message', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 1]))
        ->post('/converse/support/web', ['messages' => [['id' => 'm1', 'role' => 'assistant', 'content' => 'Hi']]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['messages' => 'The turn has no user message.']);

    PersistentMemoryAgent::assertNeverPrompted();
});

it('registers a send route for every web connection ahead of the webhook', function (): void {
    config()->set('converse.connections.admin', ['driver' => 'web', 'middleware' => ['web']]);

    reregisterWebRoutes();

    $match = fn (string $uri): string => Route::getRoutes()->match(request()->create($uri, 'POST'))->getActionName();

    expect($match('/converse/support/web'))->toBe(WebChatController::class)
        ->and($match('/converse/support/admin'))->toBe(WebChatController::class)
        ->and($match('/converse/support/slack'))->toBe(WebhookController::class)
        ->and($match('/converse/support/webby'))->toBe(WebhookController::class)
        ->and(Route::getRoutes()->getByName('converse.admin.send')->gatherMiddleware())->toBe([PrefersJsonResponses::class, 'web'])
        ->and(Route::getRoutes()->getByName('converse.web.send')->gatherMiddleware())->toBe([PrefersJsonResponses::class, 'web', 'auth']);
});

it('leaves the webhook route unconstrained without web connections', function (): void {
    config()->set('converse.connections.web');

    reregisterWebRoutes();

    expect(Route::getRoutes()->getByName('converse.webhook')->wheres)->toBeEmpty()
        ->and(Route::getRoutes()->getByName('converse.web.send'))->toBeNull();
});

it("remembers the conversation on the signed in user's thread", function (): void {
    PersistentMemoryAgent::fake(['First', 'Second']);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]))->post('/converse/support/web', webTurn('hello'));
    $this->actingAs(new GenericUser(['id' => 7]))->post('/converse/support/web', webTurn('again'));

    $conversationId = app(ConversationStore::class)->agentConversation('support', new Thread('web', GenericUser::class.':7', 'thread-1'));
    $conversation = DB::table('agent_conversations')->sole();

    expect($conversationId)->toBe($conversation->id)
        ->and($conversation->participant_type)->toBe(GenericUser::class)
        ->and($conversation->participant_id)->toBe(7)
        ->and(DB::table('agent_conversation_messages')->where('conversation_id', $conversationId)->count())->toBe(4)
        ->and(DB::table('converse_threads')->sole()->external_id)->toBe(rawurlencode(GenericUser::class.':7').':thread-1');
});

it("gives a guessed conversation id its own conversation, never the owner's", function (): void {
    PersistentMemoryAgent::fake(['Mine', 'Yours']);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]))->post('/converse/support/web', webTurn('secret'));
    $this->actingAs(new GenericUser(['id' => 8]))->post('/converse/support/web', webTurn('show me'));

    $store = app(ConversationStore::class);

    expect($store->agentConversation('support', new Thread('web', GenericUser::class.':8', 'thread-1')))
        ->not->toBeNull()
        ->not->toBe($store->agentConversation('support', new Thread('web', GenericUser::class.':7', 'thread-1')))
        ->and(DB::table('agent_conversations')->pluck('participant_id')->sort()->values()->all())->toBe([7, 8]);
});

it('starts a fresh conversation when the browser names none', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $response = $this->actingAs(new GenericUser(['id' => 7]))->post('/converse/support/web', webTurn(threadId: null));

    expect(webFrames($response)->first()['threadId'])->toBeString()->toMatch('/^[0-9a-f-]{36}$/');
});

it('rejects a conversation id in the internal thread form', function (string $threadId): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]))
        ->post('/converse/support/web', webTurn(threadId: $threadId))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('threadId');

    PersistentMemoryAgent::assertNeverPrompted();
})->with(['7:thread-1', 'a/b', str_repeat('a', 65)]);

it('validates the shape of the turn', function (array $body, string $error): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]))
        ->post('/converse/support/web', $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($error);

    PersistentMemoryAgent::assertNeverPrompted();
})->with([
    'no messages or resume' => [['threadId' => 'thread-1'], 'messages'],
    'messages not a list' => [['messages' => 'hi'], 'messages'],
    'message without a role' => [['messages' => [['content' => 'hi']]], 'messages.0.role'],
    'resume not a list' => [['resume' => 'yes'], 'resume'],
]);

it('checks the bot before validating the turn', function (): void {
    $this->actingAs(new GenericUser(['id' => 7]))->post('/converse/missing/web', [])->assertNotFound();
});

it('keeps two guards with the same user id apart on one connection', function (): void {
    PersistentMemoryAgent::fake(['Mine', 'Yours']);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]))->post('/converse/support/web', webTurn('secret'));
    $this->actingAs(new WebAdmin(['id' => 7]))->post('/converse/support/web', webTurn('show me'));

    expect(DB::table('converse_threads')->count())->toBe(2)
        ->and(DB::table('agent_conversations')->pluck('participant_type')->sort()->values()->all())->toBe([GenericUser::class, WebAdmin::class]);
});

it('refuses to continue a conversation stored for someone else', function (): void {
    PersistentMemoryAgent::fake(['Mine', 'Yours']);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]))->post('/converse/support/web', webTurn('secret'));

    $store = app(ConversationStore::class);
    $owned = $store->agentConversation('support', new Thread('web', GenericUser::class.':7', 'thread-1'));
    $store->putAgentConversation('support', new Thread('web', GenericUser::class.':8', 'thread-1'), (string) $owned);

    $this->actingAs(new GenericUser(['id' => 8]))->post('/converse/support/web', webTurn('show me'))->assertForbidden();

    PersistentMemoryAgent::assertNotPrompted('show me');
});

class WebAdmin extends GenericUser {}

it('writes the turn to the run log and completes the run', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $response = $this->actingAs(new GenericUser(['id' => 7]))->post('/converse/support/web', webTurn());
    $streamed = webFrames($response)->pluck('type')->all();

    $run = Run::query()->sole();
    $logged = RunEvent::query()->orderBy('sequence')->pluck('payload')->pluck('type')->all();

    expect($run->status)->toBe(RunStatus::Completed)
        ->and($run->finished_at)->not->toBeNull()
        ->and(array_slice($logged, 0, 3))->toBe(['TEXT_MESSAGE_START', 'TEXT_MESSAGE_CONTENT', 'TEXT_MESSAGE_END'])
        ->and(array_slice($logged, 3))->toBe($streamed)
        ->and(DB::table('agent_conversation_messages')->where('role', 'user')->count())->toBe(1);
});

it('tells a sender the thread is answering when another turn claims it first', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $thread = webThread();
    app(RunStore::class)->claim($thread, 'live-run', 30);

    app()->instance(RunStore::class, new class extends DatabaseRunStore
    {
        protected bool $checked = false;

        public function liveRun(Thread $thread): ?RunState
        {
            if ($this->checked) {
                return parent::liveRun($thread);
            }

            $this->checked = true;

            return null;
        }
    });

    $this->actingAs(new GenericUser(['id' => 7]))
        ->post('/converse/support/web', webTurn())
        ->assertStatus(409)
        ->assertJson(['runId' => 'live-run']);
});

it('tells a second sender the thread is still answering', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $thread = webThread();
    app(RunStore::class)->claim($thread, 'live-run', 30);
    app(RunStore::class)->append('live-run', [['type' => 'RUN_STARTED'], ['type' => 'TEXT_MESSAGE_START']]);

    $this->actingAs(new GenericUser(['id' => 7]))
        ->post('/converse/support/web', webTurn())
        ->assertStatus(409)
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson(['message' => 'This chat thread is already answering.', 'runId' => 'live-run', 'lastSequence' => 2]);

    PersistentMemoryAgent::assertNeverPrompted();
});

it("accepts a send once the stuck run's timeout runs out", function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $thread = webThread();
    app(RunStore::class)->claim($thread, 'stuck-run', 30);

    $this->travel(31)->seconds();

    $this->actingAs(new GenericUser(['id' => 7]))->post('/converse/support/web', webTurn())->assertAccepted();

    expect(app(RunStore::class)->status('stuck-run'))->toBe(RunStatus::Failed);
});

it('streams a masked error and fails the run when the agent throws', function (): void {
    Exceptions::fake();

    Converse::agent('support', ThrowingWebAgent::class)->connection('web');

    $response = $this->actingAs(new GenericUser(['id' => 7]))->post('/converse/support/web', webTurn());

    expect(webFrames($response)->last())->toBe(['type' => 'RUN_ERROR', 'message' => 'An error occurred.'])
        ->and(webFrames($response)->toJson())->not->toContain('secret')
        ->and(Run::query()->sole()->status)->toBe(RunStatus::Failed);
});

it('releases the thread when the prompt cannot be recorded', function (): void {
    PersistentMemoryAgent::fake(['Mine']);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]))->post('/converse/support/web', webTurn());

    $store = app(ConversationStore::class);
    $store->putAgentConversation('support', webThread(8), (string) $store->agentConversation('support', new Thread('web', GenericUser::class.':7', 'thread-1')));

    $this->actingAs(new GenericUser(['id' => 8]))->post('/converse/support/web', webTurn())->assertForbidden();

    expect(Run::query()->where('status', RunStatus::Failed)->count())->toBe(1)
        ->and(Run::query()->live()->count())->toBe(0);
});

it("gives runs the connection's run timeout plus one idle window", function (): void {
    config()->set('converse.connections.web.run_timeout', 120);
    config()->set('converse.connections.web.idle_timeout', 5);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]))->post('/converse/support/web', webTurn());

    expect(Run::query()->sole()->timeout_seconds)->toBe(125);
});

class ThrowingWebAgent extends PersistentMemoryAgent
{
    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        throw new RuntimeException('The secret database password.');
    }
}
