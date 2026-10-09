<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Converse\Ai\RecordedPromptConversationStore;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Models\ThreadEvent;
use Laravel\Converse\Runs\TurnRunner;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;

beforeEach(function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]));
    $this->runs = app(RunStore::class);
    $this->thread = webThread();
});

function cancelRun(string $runId = 'run-1', string $threadId = 'thread-1'): TestResponse
{
    return test()->postJson("/converse/support/web/{$threadId}/runs/{$runId}/cancel");
}

it('stops a live run and frees its thread', function (): void {
    $this->runs->claim($this->thread, 'run-1', 630);
    $this->runs->append('run-1', [['type' => 'RUN_STARTED']]);

    cancelRun()
        ->assertStatus(202)
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson(['status' => 'accepted', 'threadId' => 'thread-1', 'runId' => 'run-1']);

    expect($this->runs->status('run-1'))->toBe(RunStatus::Cancelled)
        ->and(ThreadEvent::query()->orderByDesc('sequence')->first()->payload)->toBe(['type' => 'RUN_CANCELLED', 'threadId' => 'thread-1', 'runId' => 'run-1'])
        ->and($this->runs->claim($this->thread, 'run-2', 630))->toBeTrue();
});

it('has nothing to stop for a finished, unknown or expired run', function (string $runId): void {
    $this->runs->claim($this->thread, 'finished', 630);
    $this->runs->finish('finished', RunStatus::Completed);
    $this->runs->claim($this->thread, 'expired', 30);

    $this->travel(31)->seconds();

    cancelRun($runId)->assertOk()->assertExactJson(['status' => 'no_active_run']);
})->with(['finished', 'missing', 'expired']);

it("never stops a run on someone else's thread", function (): void {
    $theirs = webThread(8);
    $this->runs->claim($theirs, 'their-run', 630);

    cancelRun('their-run')->assertOk()->assertExactJson(['status' => 'no_active_run']);

    expect($this->runs->status('their-run'))->toBe(RunStatus::Queued);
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

    $thread = webThread(7, bot: 'memory');
    $turn = webAgentTurn(new PersistentMemoryAgent, agentChatInput('hi'), $thread);

    $runs = app(RunStore::class);
    $runs->claim($thread, 'run-1', 630);
    app(TurnRunner::class)->recordPrompt($turn, 'run-1');
    $runs->append('run-1', [['type' => 'RUN_STARTED'], ['type' => 'TEXT_MESSAGE_CONTENT', 'messageId' => 'a1', 'delta' => 'Half an ans']]);

    test()->postJson('/converse/memory/web/thread-1/runs/run-1/cancel')->assertStatus(202);

    return 'run-1';
}

it('hands a reload the cancelled run so the partial answer comes back', function (): void {
    cancelledMidAnswer();

    $offset = Converse::chat('memory')->toArray()['offset'];
    $replay = serverSentEvents($this->get("/converse/memory/web/thread-1/stream?offset={$offset}&follow=0"));

    expect($offset)->toBe(0)
        ->and($replay['events'][0]['payload'])->toMatchArray(['type' => 'TEXT_MESSAGE_START', 'role' => 'user'])
        ->and(collect($replay['events'])->pluck('payload.delta')->filter()->values()->all())->toBe(['hi', 'Half an ans'])
        ->and(collect($replay['events'])->last()['payload']['type'])->toBe('RUN_CANCELLED')
        ->and($replay['end'])->toBe(['reason' => 'up-to-date', 'offset' => 6, 'live' => false]);
});

it('stops handing back a cancelled run once a later turn answered', function (): void {
    cancelledMidAnswer();

    PersistentMemoryAgent::fake(['Full answer']);

    postWebTurn('again', 'memory', 'm2');

    expect(Converse::chat('memory')->toArray()['offset'])->toBe($this->runs->lastEventSequence(webThread(7, bot: 'memory')));
});

it("hands back nothing once the cancelled run's log is gone", function (): void {
    cancelledMidAnswer();

    ThreadEvent::query()->delete();

    expect(Converse::chat('memory')->toArray()['offset'])->toBe(6);
});

it('hands back nothing when the conversation store cannot page', function (): void {
    cancelledMidAnswer();

    $store = app(ConversationStore::class);
    app()->instance(ConversationStore::class, new RecordedPromptConversationStore($store, 'unused', 'unused', 'unused'));

    expect(Converse::chat('memory')->toArray()['offset'])->toBe(6);
});

it('hands back nothing for an interrupted run without a recorded prompt', function (): void {
    cancelledMidAnswer();

    Run::query()->update(['prompt_message_id' => null]);

    expect(Converse::chat('memory')->toArray()['offset'])->toBe(6);
});

it('hands back the newest interrupted run, even when two share a second', function (): void {
    cancelledMidAnswer();

    $thread = webThread(7, bot: 'memory');
    $this->runs->claim($thread, 'run-0', 630);
    $this->runs->append('run-0', [['type' => 'RUN_STARTED']]);
    $this->runs->finish('run-0', RunStatus::Failed);

    expect($this->runs->lastInterruptedRun($thread)?->id())->toBe('run-1');
});
