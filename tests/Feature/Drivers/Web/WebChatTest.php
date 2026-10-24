<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Drivers\Web\WebTranscript;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Exceptions\AgentException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Http\Controllers\Web\WebChatController;
use Laravel\Converse\Http\Controllers\WebhookController;
use Laravel\Converse\Http\Middleware\ExpectsJsonOrEventStream;
use Laravel\Converse\Models\Run;
use Laravel\Converse\RunState;
use Laravel\Converse\Storage\DatabaseRunStore;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;
use Laravel\Converse\Thread;

beforeEach(function (): void {
    Storage::fake('attachments');

    config()->set('converse.attachments.disk', 'attachments');

    PersistentMemoryAgent::fake(['Hello!']);

    $this->actingAs(new GenericUser(['id' => 7]));
});

/**
 * @return Collection<int, array<string, mixed>>
 */
function webFrames(TestResponse $response): Collection
{
    return streamFrames(test()->get("/converse/support/web/{$response->json('threadId')}/stream?offset={$response->json('offset')}&follow=0"));
}

it('streams an agent turn to the signed in user', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $response = $this->postJson('/converse/support/web', webTurnPayload(extra: ['runId' => 'run-1']));

    $response->assertAccepted()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson(['threadId' => 'thread-1', 'runId' => Run::query()->sole()->id, 'offset' => 0]);

    $frames = webFrames($response);

    expect($frames->first())->toMatchArray(['type' => 'TEXT_MESSAGE_START', 'role' => 'user', 'clientMessageId' => 'm1'])
        ->and($frames->first()['messageId'])->not->toBe('m1')->toBe(DB::table('agent_conversation_messages')->where('role', 'user')->value('id'))
        ->and($frames->firstWhere('type', 'RUN_STARTED'))->toMatchArray(['threadId' => 'thread-1', 'runId' => Run::query()->sole()->id])
        ->and($frames->last())->toMatchArray(['type' => 'RUN_FINISHED', 'threadId' => 'thread-1'])
        ->and($frames->where('type', 'TEXT_MESSAGE_CONTENT')->pluck('delta')->all())->toBe(['Hi there', 'Hello!']);

    PersistentMemoryAgent::assertPrompted('Hi there');
});

it('has no newest user message on an agent thread without a conversation', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    expect(app(WebTranscript::class)->newestUserMessageId(webThread()))->toBeNull();
});

it('resolves the agent from a closure', function (): void {
    Converse::agent('support', fn (): PersistentMemoryAgent => new PersistentMemoryAgent)->connection('web');

    $response = postWebTurn();

    expect(webFrames($response)->where('type', 'TEXT_MESSAGE_CONTENT')->pluck('delta')->last())->toBe('Hello!');
});

it('fails loudly when the closure does not resolve an agent', function (): void {
    Converse::agent('support', fn (): stdClass => new stdClass)->connection('web');

    $this->withoutExceptionHandling();

    postWebTurn();
})->throws(AgentException::class, 'Bot [support] did not resolve a Laravel AI agent.');

it('rejects a guest with a 401 rather than a redirect to login', function (array $headers, array $middleware): void {
    $this->app['auth']->forgetGuards();

    config()->set('converse.connections.web.middleware', $middleware);

    reregisterWebRoutes();

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->post('/converse/support/web', webTurnPayload(), $headers)
        ->assertUnauthorized()
        ->assertJson(['message' => 'Unauthenticated.']);

    PersistentMemoryAgent::assertNeverPrompted();
})->with([
    'json request' => [['Accept' => 'application/json'], ['web', 'auth']],
    'browser request' => [['Accept' => 'text/event-stream'], ['web', 'auth']],
    'connection without a session' => [[], []],
]);

it('leaves a request that already expects json alone', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->post('/converse/support/web', webTurnPayload(), ['Accept' => 'application/json'])->assertAccepted();

    expect(request()->header('Accept'))->toBe('application/json');
});

it('returns not found for an unregistered bot', function (): void {
    postWebTurn(bot: 'missing')->assertNotFound();
});

it('returns not found for a bot not bound to the web connection', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('slack');

    postWebTurn()->assertNotFound();

    PersistentMemoryAgent::assertNeverPrompted();
});

it('rejects a turn without a user message', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->post('/converse/support/web', ['messages' => [['id' => 'm1', 'role' => 'assistant', 'content' => 'Hi']]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['messages' => 'The turn has no user message.']);

    PersistentMemoryAgent::assertNeverPrompted();
});

it('registers a send route for every web connection ahead of the webhook', function (): void {
    config()->set('converse.connections.admin', ['driver' => 'web', 'middleware' => ['web', 'auth']]);

    reregisterWebRoutes();

    $match = fn (string $uri): string => Route::getRoutes()->match(request()->create($uri, 'POST'))->getActionName();

    expect($match('/converse/support/web'))->toBe(WebChatController::class)
        ->and($match('/converse/support/admin'))->toBe(WebChatController::class)
        ->and($match('/converse/support/slack'))->toBe(WebhookController::class)
        ->and($match('/converse/support/webby'))->toBe(WebhookController::class)
        ->and(Route::getRoutes()->getByName('converse.admin.send')->gatherMiddleware())->toBe([ExpectsJsonOrEventStream::class, 'web', 'auth'])
        ->and(Route::getRoutes()->getByName('converse.web.send')->gatherMiddleware())->toBe([ExpectsJsonOrEventStream::class, 'web']);
});

it("remembers the conversation on the signed in user's thread", function (): void {
    PersistentMemoryAgent::fake(['First', 'Second']);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    postWebTurn('hello');
    postWebTurn('again', messageId: 'm2');

    $conversationId = app(ConversationStore::class)->agentConversation(webThread(7));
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

    postWebTurn('secret');
    $this->actingAs(new GenericUser(['id' => 8]));
    postWebTurn('show me');

    $store = app(ConversationStore::class);

    expect($store->agentConversation(webThread(8)))
        ->not->toBeNull()
        ->not->toBe($store->agentConversation(webThread(7)))
        ->and(DB::table('agent_conversations')->pluck('participant_id')->sort()->values()->all())->toBe([7, 8]);
});

it('starts a fresh conversation when the browser names none', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $response = postWebTurn(threadId: null);

    expect(webFrames($response)->firstWhere('type', 'RUN_STARTED')['threadId'])->toBeString()->toMatch('/^[0-9a-f-]{36}$/');
});

it('rejects a conversation id in the internal thread form', function (string $threadId): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    postWebTurn(threadId: $threadId)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('threadId');

    PersistentMemoryAgent::assertNeverPrompted();
})->with(['7:thread-1', 'a/b', str_repeat('a', 65)]);

it('validates the shape of the turn', function (array $body, string $error): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->post('/converse/support/web', $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($error);

    PersistentMemoryAgent::assertNeverPrompted();
})->with([
    'no messages or resume' => [['threadId' => 'thread-1'], 'messages'],
    'messages not a list' => [['messages' => 'hi'], 'messages'],
    'message without a role' => [['messages' => [['content' => 'hi']]], 'messages.0.role'],
    'resume not a list' => [['resume' => 'yes'], 'resume'],
    'message id too long' => [['messages' => [['id' => str_repeat('a', 65), 'role' => 'user', 'content' => 'hi']]], 'messages.0.id'],
    'resume entry without an interrupt' => [['resume' => [['status' => 'resolved', 'payload' => ['approved' => true]]]], 'resume.0.interruptId'],
]);

it('rejects attachments outside the upload policy before claiming a run', function (array $part, string $error): void {
    config()->set('converse.attachments.max_bytes', 100);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->postJson('/converse/support/web', webTurnPayload(extra: ['messages' => [['id' => 'm1', 'role' => 'user', 'content' => [
        ['type' => 'text', 'text' => 'Look at this'],
        $part,
    ]]]]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($error);

    expect(Run::query()->count())->toBe(0);

    PersistentMemoryAgent::assertNeverPrompted();
})->with([
    'too large' => [webImagePart(pngBytes().str_repeat("\0", 100)), 'messages.0.content.1.source.value'],
    'disallowed type' => [['type' => 'video', 'source' => ['type' => 'data', 'value' => base64_encode('1'), 'mimeType' => 'video/mp4']], 'messages.0.content.1.source.mimeType'],
    'undeclared type' => [['type' => 'image', 'source' => ['type' => 'data', 'value' => base64_encode(pngBytes())]], 'messages.0.content.1.source.mimeType'],
    'remote source' => [['type' => 'image', 'source' => ['type' => 'url', 'value' => 'https://example.com/receipt.png', 'mimeType' => 'image/png']], 'messages.0.content.1.source.type'],
    'unknown source' => [['type' => 'image', 'source' => ['type' => 'file', 'value' => 'receipt.png', 'mimeType' => 'image/png']], 'messages.0.content.1.source.type'],
    'invalid base64' => [['type' => 'image', 'source' => ['type' => 'data', 'value' => 'not base64!', 'mimeType' => 'image/png']], 'messages.0.content.1.source.value'],
    'contents of a disallowed type' => [webImagePart("\x7fELF\x02\x01\x01\0"), 'messages.0.content.1.source.value'],
    'contents unlike the declared type' => [webImagePart('Just some text.'), 'messages.0.content.1.source.value'],
    'declared type unlike the part' => [['type' => 'image', 'source' => ['type' => 'data', 'value' => base64_encode('%PDF-1.4'), 'mimeType' => 'application/pdf']], 'messages.0.content.1.source.mimeType'],
    'unknown part' => [['type' => 'binary', 'data' => '1'], 'messages.0.content.1.type'],
]);

it('names the size limit an attachment exceeds', function (string $contents): void {
    config()->set('converse.attachments.max_bytes', 100);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->postJson('/converse/support/web', webTurnPayload(extra: ['messages' => [['id' => 'm1', 'role' => 'user', 'content' => [webImagePart($contents)]]]]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['messages.0.content.0.source.value' => 'The attachment may not be larger than 100 B.']);
})->with([
    'by its encoded length' => [pngBytes().str_repeat("\0", 200)],
    'by its decoded length' => [pngBytes().str_repeat("\0", 101 - strlen(pngBytes()))],
]);

it('rejects more attachments than the upload policy allows', function (): void {
    config()->set('converse.attachments.max_files', 1);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $image = webImagePart();

    $this->postJson('/converse/support/web', webTurnPayload(extra: ['messages' => [['id' => 'm1', 'role' => 'user', 'content' => [$image, $image]]]]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['files' => 'The turn may carry at most 1 attachment.']);

    expect(Run::query()->count())->toBe(0);
});

it('accepts attachments within the upload policy', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->postJson('/converse/support/web', webTurnPayload(extra: ['messages' => [['id' => 'm1', 'role' => 'user', 'content' => [
        ['type' => 'text', 'text' => 'Look at this'],
        webImagePart(),
    ]]]]))->assertAccepted();

    PersistentMemoryAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->attachments->count() === 1);
});

it('accepts an attachment exactly at the upload size limit', function (): void {
    config()->set('converse.attachments.max_bytes', strlen(pngBytes()));

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->postJson('/converse/support/web', webTurnPayload(extra: ['messages' => [['id' => 'm1', 'role' => 'user', 'content' => [
        ['type' => 'text', 'text' => 'Look at this'],
        webImagePart(),
    ]]]]))->assertAccepted();
});

it('claims no run when bot middleware drops a message to an agent', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)
        ->connection('web')
        ->middleware(fn (BotEvent $event, Closure $next): mixed => $event->user()->id() === '7' ? null : $next($event));

    postWebTurn()
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'This bot does not accept that message.'])
        ->assertHeader('Cache-Control', 'no-store, private');

    expect(Run::query()->count())->toBe(0);

    PersistentMemoryAgent::assertNeverPrompted();
});

it('checks the bot before validating the turn', function (): void {
    $this->post('/converse/missing/web', [])->assertNotFound();
});

it('keeps two guards with the same user id apart on one connection', function (): void {
    PersistentMemoryAgent::fake(['Mine', 'Yours']);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    postWebTurn('secret');
    $this->actingAs(new WebAdmin(['id' => 7]));
    postWebTurn('show me');

    expect(DB::table('converse_threads')->count())->toBe(2)
        ->and(DB::table('agent_conversations')->pluck('participant_type')->sort()->values()->all())->toBe([GenericUser::class, WebAdmin::class]);
});

it('refuses to continue a conversation stored for someone else', function (): void {
    PersistentMemoryAgent::fake(['Mine', 'Yours']);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    postWebTurn('secret');

    $store = app(ConversationStore::class);
    $owned = $store->agentConversation(webThread(7));
    $store->putAgentConversation(webThread(8), (string) $owned);

    $this->actingAs(new GenericUser(['id' => 8]));

    postWebTurn('show me')->assertForbidden();

    PersistentMemoryAgent::assertNotPrompted('show me');
});

class WebAdmin extends GenericUser {}

it('writes the turn to the run log and completes the run', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $response = postWebTurn();
    $streamed = webFrames($response)->pluck('type')->all();

    $run = Run::query()->sole();
    $logged = threadEventTypes();

    expect($run->status)->toBe(RunStatus::Completed)
        ->and($run->finished_at)->not->toBeNull()
        ->and(array_slice($logged, 0, 4))->toBe(['TEXT_MESSAGE_START', 'TEXT_MESSAGE_CONTENT', 'TEXT_MESSAGE_END', 'RUN_STARTED'])
        ->and($logged)->toBe($streamed)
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

    postWebTurn()
        ->assertStatus(409)
        ->assertJson(['runId' => 'live-run']);
});

it('tells a second sender the thread is still answering', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $thread = webThread();
    app(RunStore::class)->claim($thread, 'live-run', 30);
    app(RunStore::class)->append('live-run', [['type' => 'RUN_STARTED'], ['type' => 'TEXT_MESSAGE_START']]);

    postWebTurn()
        ->assertStatus(409)
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson(['message' => 'This chat thread is already answering.', 'threadId' => 'thread-1', 'runId' => 'live-run', 'offset' => 0]);

    PersistentMemoryAgent::assertNeverPrompted();
});

it("accepts a send once the stuck run's timeout runs out", function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $thread = webThread();
    app(RunStore::class)->claim($thread, 'stuck-run', 30);

    $this->travel(31)->seconds();

    postWebTurn()->assertAccepted();

    expect(app(RunStore::class)->status('stuck-run'))->toBe(RunStatus::Failed);
});

it('streams a masked error and fails the run when the agent throws', function (): void {
    Exceptions::fake();

    Converse::agent('support', ThrowingWebAgent::class)->connection('web');

    $response = postWebTurn();

    expect(webFrames($response)->last())->toBe(['type' => 'RUN_ERROR', 'message' => 'An error occurred.'])
        ->and(webFrames($response)->toJson())->not->toContain('secret')
        ->and(Run::query()->sole()->status)->toBe(RunStatus::Failed);
});

it('releases the thread when the prompt cannot be recorded', function (): void {
    PersistentMemoryAgent::fake(['Mine']);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    postWebTurn();

    $store = app(ConversationStore::class);
    $store->putAgentConversation(webThread(8), (string) $store->agentConversation(webThread(7)));

    $this->actingAs(new GenericUser(['id' => 8]));

    postWebTurn()->assertForbidden();

    expect(Run::query()->where('status', RunStatus::Failed)->count())->toBe(1)
        ->and(Run::query()->live()->count())->toBe(0);
});

it("gives runs the connection's run timeout plus one idle window", function (): void {
    config()->set('converse.connections.web.run_timeout', 120);
    config()->set('converse.connections.web.idle_timeout', 5);
    $this->freezeTime();

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    postWebTurn();

    expect(Run::query()->sole()->expires_at->timestamp)->toBe(now()->addSeconds(125)->timestamp);
});

class ThrowingWebAgent extends PersistentMemoryAgent
{
    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        throw new RuntimeException('The secret database password.');
    }
}
