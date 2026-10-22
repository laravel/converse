<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Queue\SyncQueue;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Illuminate\Testing\TestResponse;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Exceptions\AgentException;
use Laravel\Converse\Exceptions\ConverseException;
use Laravel\Converse\Exceptions\TurnTimedOutException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\RunWebTurn;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Models\ThreadEvent;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;
use Laravel\Converse\User;

beforeEach(function (): void {
    Queue::fake();

    config()->set('converse.connections.web.queue', true);
    config()->set('converse.queue.connection', 'redis');
    config()->set('converse.queue.name', 'converse');
    config()->set('queue.connections.redis.retry_after', 90);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]));
});

it('queues the turn on the converse queue and leaves the run queued', function (): void {
    $response = postWebTurn()->assertAccepted();

    Queue::assertPushedOn('converse', RunWebTurn::class, fn (RunWebTurn $job): bool => $job->connection === 'redis' && $job->timeout === 60 && new SyncQueue()->getJobTries($job) === 1);

    expect(Run::query()->sole()->status)->toBe(RunStatus::Queued)
        ->and($response->json('offset'))->toBe(0)
        ->and(threadEventTypes())->toBe(['TEXT_MESSAGE_START', 'TEXT_MESSAGE_CONTENT', 'TEXT_MESSAGE_END']);
});

it('queues only the newest message of a turn that carries its history', function (): void {
    $this->postJson('/converse/support/web', webTurnPayload(extra: ['messages' => [
        ['id' => 'm0', 'role' => 'user', 'content' => 'Earlier question'],
        ['id' => 'a0', 'role' => 'assistant', 'content' => 'Earlier answer'],
        ['id' => 'm1', 'role' => 'user', 'content' => 'Hi there'],
    ]]))->assertAccepted();

    $job = serialize(Queue::pushed(RunWebTurn::class)->sole());

    expect($job)->toContain('Hi there')
        ->not->toContain('Earlier question')
        ->not->toContain('Earlier answer');
});

it('shows every tab the prompt of a queued turn and keeps them following', function (): void {
    postWebTurn()->assertAccepted();

    $stream = serverSentEvents($this->get('/converse/support/web/thread-1/stream?offset=0&follow=0'));

    expect(collect($stream['events'])->pluck('payload.delta')->filter()->values()->all())->toBe(['Hi there'])
        ->and($stream['end'])->toBe(['reason' => 'up-to-date', 'offset' => 3, 'live' => true]);
});

it('runs the queued turn on a worker without storing the prompt twice', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    postWebTurn();
    workQueuedWebTurns();

    expect(Run::query()->sole()->status)->toBe(RunStatus::Completed)
        ->and(DB::table('agent_conversations')->count())->toBe(1)
        ->and(DB::table('agent_conversation_messages')->pluck('role')->all())->toBe(['user', 'assistant']);
});

it('continues the conversation on the worker for the next turn', function (): void {
    PersistentMemoryAgent::fake(['Hello!', 'Again!']);

    postWebTurn('first');
    workQueuedWebTurns();
    Queue::fake();
    postWebTurn('second', messageId: 'm2');
    workQueuedWebTurns();

    expect(DB::table('agent_conversations')->count())->toBe(1)
        ->and(DB::table('agent_conversation_messages')->pluck('content')->all())->toBe(['first', 'Hello!', 'second', 'Again!']);
});

it('hands each turn on a shared worker its own sender as the participant without signing them in', function (): void {
    PersistentMemoryAgent::fake(['Hello!', 'Hello!']);

    $participants = [];

    Converse::agent('assistant', function (Authenticatable $participant) use (&$participants): PersistentMemoryAgent {
        $participants[] = $participant->getAuthIdentifier();

        return new PersistentMemoryAgent;
    })->connection('web');

    postWebTurn(bot: 'assistant')->assertAccepted();

    $this->actingAs(new GenericUser(['id' => 8]));

    postWebTurn(bot: 'assistant', messageId: 'm2', threadId: 'thread-2')->assertAccepted();

    app('auth')->forgetGuards();
    $participants = [];

    workQueuedWebTurns();

    expect($participants)->toBe([7, 8])
        ->and(Run::query()->where('status', RunStatus::Completed)->count())->toBe(2)
        ->and(auth()->user())->toBeNull();
});

it('frees the thread when the worker gives up on the turn', function (): void {
    postWebTurn();

    Queue::pushed(RunWebTurn::class)->first()->failed(new RuntimeException('Worker killed.'));

    expect(Run::query()->sole()->status)->toBe(RunStatus::Failed)
        ->and(app(RunStore::class)->liveRun(webThread()))->toBeNull();
});

it('reports a turn that outlives its run timeout and tells the browser it took too long', function (): void {
    Exceptions::fake();

    postWebTurn();

    $timeout = new TimeoutExceededException('Laravel\\Converse\\Jobs\\RunWebTurn has timed out.');

    Queue::pushed(RunWebTurn::class)->first()->failed($timeout);

    $runId = Run::query()->sole()->id;

    Exceptions::assertReported(fn (TurnTimedOutException $exception): bool => $exception->getMessage() === "The [support] bot's web turn [{$runId}] exceeded its [60] second run timeout and was stopped. Raise [converse.connections.web.run_timeout] (CONVERSE_WEB_RUN_TIMEOUT), and keep the queue connection's [retry_after] above it."
        && $exception->getPrevious() === $timeout);

    expect(Run::query()->sole()->status)->toBe(RunStatus::Failed)
        ->and(ThreadEvent::query()->pluck('payload')->last())->toBe(['type' => 'RUN_ERROR', 'message' => 'The response took too long and was stopped.']);
});

it('does not report a turn the worker gave up on for another reason', function (): void {
    Exceptions::fake();

    postWebTurn();

    Queue::pushed(RunWebTurn::class)->first()->failed(new RuntimeException('Worker killed.'));

    Exceptions::assertNotReported(TurnTimedOutException::class);

    expect(ThreadEvent::query()->pluck('payload')->last())->toBe(['type' => 'RUN_ERROR', 'message' => 'An error occurred.']);
});

it('ends the thread stream with an error when the turn cannot be queued after its prompt', function (): void {
    Queue::swap(new class(app()) extends QueueFake
    {
        public function push($job, $data = '', $queue = null): mixed
        {
            throw new RuntimeException('The queue is down.');
        }
    });

    $this->withoutExceptionHandling();

    expect(fn (): TestResponse => postWebTurn())->toThrow(RuntimeException::class, 'The queue is down.')
        ->and(threadEventTypes())->toBe(['TEXT_MESSAGE_START', 'TEXT_MESSAGE_CONTENT', 'TEXT_MESSAGE_END', 'RUN_ERROR'])
        ->and(Run::query()->sole()->status)->toBe(RunStatus::Failed)
        ->and(app(RunStore::class)->liveRun(webThread()))->toBeNull();
});

it('runs turns after the response when told not to queue them', function (): void {
    config()->set('converse.connections.web.queue', false);

    postWebTurn();

    expect(Queue::pushed(RunWebTurn::class)->sole()->connection)->toBe('sync');
});

it('runs turns after the response when the queue connection is sync', function (): void {
    config()->set('queue.connections.redis.driver', 'sync');

    postWebTurn();

    expect(Queue::pushed(RunWebTurn::class)->sole()->connection)->toBe('sync');
});

it('refuses to queue a turn on a connection that would retry it while it runs', function (): void {
    config()->set('queue.connections.redis.retry_after', 45);

    $this->withoutExceptionHandling();

    expect(fn (): TestResponse => postWebTurn())->toThrow(ConverseException::class, "Queue connection [redis] retries jobs after [45] seconds, within a web turn's [60] second run timeout. Raise its [retry_after] above the run timeout.")
        ->and(Run::query()->exists())->toBeFalse();

    Queue::assertNothingPushed();
});

it('ends a queued run with an error once the worker gives up on building its turn', function (): void {
    Exceptions::fake();

    Converse::agent('helper', fn (): stdClass => new stdClass)->connection('web');

    $runs = app(RunStore::class);
    $runs->claim(webThread(bot: 'helper'), 'run-1', 630);

    $job = new RunWebTurn(
        thread: webThread(bot: 'helper'),
        event: Message::make(thread: webThread(bot: 'helper'), text: 'hi', user: new User('7'), sentAt: new DateTimeImmutable)->withDirectMessage()->withId('m1'),
        runId: 'run-1',
        input: ['messages' => [['id' => 'm1', 'role' => 'user', 'content' => 'hi']]],
        participant: new GenericUser(['id' => 7]),
        timeout: 600,
    );

    expect(fn () => app()->call($job->handle(...)))->toThrow(AgentException::class)
        ->and($runs->status('run-1'))->toBe(RunStatus::Queued);

    $job->failed(new AgentException('The worker gave up.'));

    expect($runs->status('run-1'))->toBe(RunStatus::Failed)
        ->and(ThreadEvent::query()->pluck('payload')->last())->toBe(['type' => 'RUN_ERROR', 'message' => 'An error occurred.']);
});
