<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\AgentUserInteraction\AgentUserInteraction;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Converse\Ai\AgentTurn;
use Laravel\Converse\Ai\RecordedPromptConversationStore;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Models\RunEvent;
use Laravel\Converse\Runs\TurnRunner;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;
use Laravel\Converse\Tests\Fixtures\SupportAgent;
use Laravel\Converse\Thread;

beforeEach(function (): void {
    Converse::agent('support', SupportAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]));
    $this->runs = app(RunStore::class);
    $this->thread = new Thread('web', GenericUser::class.':7', 'thread-1', directMessage: true, bot: 'support');
});

function cancelRun(string $runId = 'run-1', string $threadId = 'thread-1'): TestResponse
{
    return test()->postJson("/converse/support/web/{$threadId}/runs/{$runId}/cancel");
}

it('stops a live run and frees its thread', function (): void {
    $this->runs->claim($this->thread, 'run-1', 1, 630);
    $this->runs->append('run-1', [['type' => 'RUN_STARTED']]);

    cancelRun()
        ->assertStatus(202)
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson(['status' => 'accepted', 'threadId' => 'thread-1', 'runId' => 'run-1']);

    expect($this->runs->status('run-1'))->toBe(RunStatus::Cancelled)
        ->and(RunEvent::query()->orderByDesc('sequence')->first()->payload)->toBe(['type' => 'RUN_CANCELLED', 'threadId' => 'thread-1', 'runId' => 'run-1'])
        ->and($this->runs->claim($this->thread, 'run-2', 1, 630))->toBeTrue();
});

it('has nothing to stop for a finished, unknown or expired run', function (string $runId): void {
    $this->runs->claim($this->thread, 'finished', 1, 630);
    $this->runs->finish('finished', RunStatus::Completed);
    $this->runs->claim($this->thread, 'expired', 1, 30);

    $this->travel(31)->seconds();

    cancelRun($runId)->assertOk()->assertExactJson(['status' => 'no_active_run']);
})->with(['finished', 'missing', 'expired']);

it("never stops a run on someone else's thread", function (): void {
    $theirs = new Thread('web', GenericUser::class.':8', 'thread-1', directMessage: true, bot: 'support');
    $this->runs->claim($theirs, 'their-run', 1, 630);

    cancelRun('their-run')->assertOk()->assertExactJson(['status' => 'no_active_run']);

    expect($this->runs->status('their-run'))->toBe(RunStatus::Running);
});

it('has nothing to stop when the run ended while cancelling', function (): void {
    $this->runs->claim($this->thread, 'run-1', 1, 630);

    Run::query()->whereKey('run-1')->update(['thread_lock' => 'released:run-1']);

    cancelRun()->assertOk()->assertExactJson(['status' => 'no_active_run']);
});

it('rejects a guest', function (): void {
    $this->app['auth']->forgetGuards();

    cancelRun()->assertUnauthorized();
});

it('never cancels by a thread id in the internal form', function (): void {
    $this->postJson('/converse/support/web/'.rawurlencode('user:7').'/runs/run-1/cancel')->assertNotFound();
});

function cancelledMidAnswer(): string
{
    Converse::agent('memory', PersistentMemoryAgent::class)->connection('web');

    $thread = new Thread('web', GenericUser::class.':7', 'thread-1', directMessage: true, bot: 'memory');
    $input = AgentUserInteraction::chat(['threadId' => 'thread-1', 'messages' => [['id' => 'm1', 'role' => 'user', 'content' => 'hi']]]);
    $turn = new AgentTurn(new PersistentMemoryAgent, $input, $thread, 'run-1', new GenericUser(['id' => 7]));

    $runs = app(RunStore::class);
    $runs->claim($thread, 'run-1', 1, 630);
    app(TurnRunner::class)->recordPrompt($turn, 'run-1');
    $runs->append('run-1', [['type' => 'RUN_STARTED'], ['type' => 'TEXT_MESSAGE_CONTENT', 'messageId' => 'a1', 'delta' => 'Half an ans']]);

    test()->postJson('/converse/memory/web/thread-1/runs/run-1/cancel')->assertStatus(202);

    return 'run-1';
}

it('hands a reload the cancelled run so the partial answer comes back', function (): void {
    cancelledMidAnswer();

    $chat = Converse::chat('memory');

    expect($chat['resume'])->toBe(['threadId' => 'thread-1', 'runId' => 'run-1']);

    $replay = $this->get('/converse/memory/web/thread-1/stream?run=run-1')->streamedContent();

    expect($replay)->toContain('Half an ans')->toContain('RUN_CANCELLED')->toContain('"reason":"settled"');
});

it('stops handing back a cancelled run once a later turn answered', function (): void {
    cancelledMidAnswer();

    PersistentMemoryAgent::fake(['Full answer']);

    $this->post('/converse/memory/web', ['threadId' => 'thread-1', 'messages' => [['id' => 'm2', 'role' => 'user', 'content' => 'again']]]);

    expect(Converse::chat('memory')['resume'])->toBeNull();
});

it("hands back nothing once the cancelled run's log is gone", function (): void {
    cancelledMidAnswer();

    RunEvent::query()->delete();

    expect(Converse::chat('memory')['resume'])->toBeNull();
});

it('hands back nothing when the conversation store cannot page', function (): void {
    cancelledMidAnswer();

    $store = app(ConversationStore::class);
    app()->instance(ConversationStore::class, new RecordedPromptConversationStore($store, 'unused', 'unused', 'unused'));

    expect(Converse::chat('memory')['resume'])->toBeNull();
});

it('hands back nothing for an interrupted run without a recorded prompt', function (): void {
    cancelledMidAnswer();

    Run::query()->update(['prompt_message_id' => null]);

    expect(Converse::chat('memory')['resume'])->toBeNull();
});

it('hands back the newest interrupted run, even when two share a second', function (): void {
    cancelledMidAnswer();

    $thread = new Thread('web', GenericUser::class.':7', 'thread-1', directMessage: true, bot: 'memory');
    $this->runs->claim($thread, 'run-0', 1, 630);
    $this->runs->append('run-0', [['type' => 'RUN_STARTED']]);
    $this->runs->finish('run-0', RunStatus::Failed);

    expect($this->runs->lastInterruptedRun($thread)?->id())->toBe('run-1');
});
