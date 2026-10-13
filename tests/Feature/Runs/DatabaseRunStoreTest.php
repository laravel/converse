<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Sleep;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Exceptions\ConverseException;
use Laravel\Converse\Exceptions\RunNoLongerLiveException;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\Models\ThreadEvent;
use Laravel\Converse\Runs\TurnEvents;
use Laravel\Converse\RunState;
use Laravel\Converse\Storage\DatabaseRunStore;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadEventRange;

beforeEach(function (): void {
    $this->store = app(RunStore::class);
    $this->thread = new Thread('web', 'user:7', 'thread-1', directMessage: true, bot: 'support');
});

it('is bound as the database run store', function (): void {
    expect($this->store)->toBeInstanceOf(DatabaseRunStore::class);
});

it('claims a thread, appends events and finishes', function (): void {
    expect($this->store->claim($this->thread, 'run-1', 30))->toBeTrue()
        ->and($this->store->append('run-1', [['type' => 'RUN_STARTED'], ['type' => 'TEXT_MESSAGE_CONTENT', 'delta' => 'Hi']]))->toEqual(new ThreadEventRange(0, 2))
        ->and($this->store->append('run-1', [['type' => 'RUN_FINISHED']]))->toEqual(new ThreadEventRange(2, 3))
        ->and($this->store->lastEventSequence($this->thread))->toBe(3)
        ->and($this->store->readThread($this->thread, after: 1))->toBe([
            ['sequence' => 2, 'payload' => ['type' => 'TEXT_MESSAGE_CONTENT', 'delta' => 'Hi']],
            ['sequence' => 3, 'payload' => ['type' => 'RUN_FINISHED']],
        ]);

    $this->store->finish('run-1', RunStatus::Completed);

    $run = Run::query()->findOrFail('run-1');

    expect($this->store->status('run-1'))->toBe(RunStatus::Completed)
        ->and($run->thread_lock)->toBe('released:run-1')
        ->and($run->finished_at)->not->toBeNull()
        ->and($run->thread->external_id)->toBe($this->thread->externalId())
        ->and($run->thread->isDirectMessage())->toBeTrue();
});

it('reads a long thread a page at a time', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);
    $this->store->append('run-1', array_fill(0, 201, ['type' => 'EVENT']));

    expect($this->store->readThread($this->thread, after: 0))->toHaveCount(200)
        ->and($this->store->readThread($this->thread, after: 200))->toBe([['sequence' => 201, 'payload' => ['type' => 'EVENT']]]);
});

it('numbers the events of every run on a thread in one sequence', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);
    $this->store->append('run-1', [['type' => 'RUN_STARTED'], ['type' => 'RUN_FINISHED']]);
    $this->store->finish('run-1', RunStatus::Completed);
    $this->store->claim($this->thread, 'run-2', 30);

    expect($this->store->appendPrompt('run-2', 'm2', [['type' => 'TEXT_MESSAGE_START']])->offset())->toBe(2)
        ->and($this->store->append('run-2', [['type' => 'RUN_STARTED']])->lastSequence())->toBe(4)
        ->and(ThreadEvent::query()->orderBy('sequence')->pluck('run_id', 'sequence')->all())->toBe([1 => 'run-1', 2 => 'run-1', 3 => 'run-2', 4 => 'run-2'])
        ->and(ThreadModel::query()->sole()->last_event_sequence)->toBe(4)
        ->and($this->store->liveRun($this->thread))->toEqual(new RunState('run-2', 2, 'm2'))
        ->and($this->store->findRun($this->thread, 'run-1'))->toEqual(new RunState('run-1', 0));
});

it('numbers each thread on its own', function (): void {
    $other = new Thread('web', 'user:7', 'thread-2', directMessage: true, bot: 'support');

    $this->store->claim($this->thread, 'run-1', 30);
    $this->store->claim($other, 'run-2', 30);
    $this->store->append('run-1', [['type' => 'RUN_STARTED'], ['type' => 'RUN_FINISHED']]);

    expect($this->store->append('run-2', [['type' => 'RUN_STARTED']]))->toEqual(new ThreadEventRange(0, 1))
        ->and($this->store->readThread($other, after: -1))->toBe([['sequence' => 1, 'payload' => ['type' => 'RUN_STARTED']]])
        ->and($this->store->lastEventSequence($this->thread))->toBe(2);
});

it('reads nothing from a thread it has never seen', function (): void {
    expect($this->store->lastEventSequence($this->thread))->toBe(0)
        ->and($this->store->firstAvailableSequence($this->thread))->toBeNull()
        ->and($this->store->readThread($this->thread, after: -1))->toBeEmpty()
        ->and(ThreadModel::query()->count())->toBe(0);
});

it('knows the first event the thread still keeps', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);
    $this->store->append('run-1', [['type' => 'RUN_STARTED'], ['type' => 'RUN_FINISHED']]);
    $this->store->finish('run-1', RunStatus::Completed);
    $this->store->claim($this->thread, 'run-2', 30);
    $this->store->append('run-2', [['type' => 'RUN_STARTED']]);

    expect($this->store->firstAvailableSequence($this->thread))->toBe(1);

    ThreadEvent::query()->where('run_id', 'run-1')->delete();

    expect($this->store->firstAvailableSequence($this->thread))->toBe(3)
        ->and($this->store->lastEventSequence($this->thread))->toBe(3)
        ->and($this->store->readThread($this->thread, after: -1))->toBe([['sequence' => 3, 'payload' => ['type' => 'RUN_STARTED']]]);
});

it('refuses a second live run on the same thread', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);

    expect($this->store->claim($this->thread, 'run-2', 30))->toBeFalse()
        ->and(Run::query()->count())->toBe(1);
});

it('claims the thread again once its run finishes', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);
    $this->store->finish('run-1', RunStatus::Completed);

    expect($this->store->claim($this->thread, 'run-2', 30))->toBeTrue();
});

it('keeps threads with the same conversation apart across connections', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);

    expect($this->store->claim(new Thread('admin', 'user:7', 'thread-1', directMessage: true, bot: 'support'), 'run-2', 30))->toBeTrue();
});

it('refuses events after the run finishes', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);
    $this->store->append('run-1', [['type' => 'RUN_STARTED']]);
    $this->store->finish('run-1', RunStatus::Completed);

    expect(fn () => $this->store->append('run-1', [['type' => 'late']]))
        ->toThrow(RunNoLongerLiveException::class, 'Run [run-1] has finished and takes no more events.')
        ->and($this->store->lastEventSequence($this->thread))->toBe(1);
});

it('lets the first finished status stand', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);

    $this->store->finish('run-1', RunStatus::Failed);
    $this->store->finish('run-1', RunStatus::Completed);

    expect($this->store->status('run-1'))->toBe(RunStatus::Failed);
});

it('only finishes a run with a finished status', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);

    expect(fn () => $this->store->finish('run-1', RunStatus::Running))
        ->toThrow(InvalidArgumentException::class, 'Run status [running] does not finish a run.')
        ->and($this->store->status('run-1'))->toBe(RunStatus::Queued)
        ->and(Run::query()->findOrFail('run-1')->thread_lock)->toBe(Run::threadLockFor(ThreadModel::query()->sole()->id));
});

it('starts a claimed run with its own timeout from the moment it starts', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);

    $this->travel(20)->seconds();

    expect($this->store->start('run-1', 600))->toBeTrue()
        ->and($this->store->status('run-1'))->toBe(RunStatus::Running)
        ->and(Run::query()->findOrFail('run-1')->expires_at->timestamp)->toBe(now()->addSeconds(600)->timestamp);
});

it('does not start a run that expired while it was queued', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);

    $this->travel(31)->seconds();

    expect($this->store->start('run-1', 600))->toBeFalse()
        ->and(Run::query()->findOrFail('run-1')->status)->toBe(RunStatus::Failed)
        ->and($this->store->readThread($this->thread, after: 0))->toBe([['sequence' => 1, 'payload' => TurnEvents::error()]]);
});

it('does not begin a finished run', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);
    $this->store->finish('run-1', RunStatus::Cancelled);

    expect($this->store->start('run-1', 30))->toBeFalse();
});

it('does not extend the timeout when events are appended', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);
    $deadline = Run::query()->findOrFail('run-1')->expires_at->timestamp;

    $this->travel(20)->seconds();

    expect($this->store->append('run-1', []))->toEqual(new ThreadEventRange(0, 0))
        ->and(ThreadEvent::query()->count())->toBe(0)
        ->and(Run::query()->findOrFail('run-1')->expires_at->timestamp)->toBe($deadline);
});

it('refuses events from a run past its timeout, even when nobody noticed yet', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);

    $this->travel(31)->seconds();

    expect(fn () => $this->store->append('run-1', [['type' => 'late']]))
        ->toThrow(RunNoLongerLiveException::class, 'Run [run-1] ran past its timeout and takes no more events.')
        ->and(ThreadEvent::query()->count())->toBe(0)
        ->and($this->store->status('run-1'))->toBe(RunStatus::Failed)
        ->and(ThreadEvent::query()->pluck('payload')->all())->toBe([TurnEvents::error()]);
});

it('ends a run that ran past its timeout with an error event, once', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);
    $this->store->append('run-1', [['type' => 'RUN_STARTED']]);

    $this->travel(31)->seconds();

    expect($this->store->liveRun($this->thread))->toBeNull()
        ->and($this->store->status('run-1'))->toBe(RunStatus::Failed)
        ->and($this->store->readThread($this->thread, after: 0))->toBe([
            ['sequence' => 1, 'payload' => ['type' => 'RUN_STARTED']],
            ['sequence' => 2, 'payload' => TurnEvents::error()],
        ]);
});

it('writes before it reads in every run transaction, since SQLite only locks a transaction on its first write', function (Closure $write): void {
    $this->store->claim($this->thread, 'run-1', 30);

    $statements = [];

    Event::listen(TransactionBeginning::class, function () use (&$statements): void {
        $statements[] = 'begin';
    });

    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    $write($this->store);

    $first = collect($statements)->filter(fn (string $statement, int $index): bool => ($statements[$index - 1] ?? null) === 'begin');

    expect($first)->not->toBeEmpty()->each->toStartWith('update');
})->with([
    'append' => [fn (RunStore $store): ThreadEventRange => $store->append('run-1', [['type' => 'RUN_STARTED']])],
    'append prompt' => [fn (RunStore $store): ThreadEventRange => $store->appendPrompt('run-1', 'm1', [['type' => 'TEXT_MESSAGE_START']])],
    'cancel' => [fn (RunStore $store): bool => $store->cancel('run-1', ['type' => 'RUN_CANCELLED'])],
    'expire' => [function (RunStore $store): void {
        test()->travel(31)->seconds();

        $store->status('run-1');
    }],
]);

it('follows a thread across runs until it goes quiet', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);
    $this->store->append('run-1', [['type' => 'RUN_STARTED'], ['type' => 'RUN_FINISHED']]);
    $this->store->finish('run-1', RunStatus::Completed);
    $this->store->claim($this->thread, 'run-2', 30);
    $this->store->append('run-2', [['type' => 'RUN_STARTED']]);

    $events = $this->store->followThread($this->thread, 1, 1, 1);

    expect(collect(iterator_to_array($events, false))->pluck('sequence')->all())->toBe([2, 3])
        ->and($events->getReturn())->toBe(['offset' => 3, 'live' => true]);
});

it('stops following a quiet thread where it started', function (): void {
    $events = $this->store->followThread($this->thread, 4, 1, 1);

    expect(iterator_to_array($events))->toBeEmpty()
        ->and($events->getReturn())->toBe(['offset' => 4, 'live' => false]);
});

it('follows a live thread with three queries per poll', function (): void {
    Sleep::fake(syncWithCarbon: true);
    Date::setTestNow(now());
    $this->store->claim($this->thread, 'run-1', 0);
    $this->store->append('run-1', [['type' => 'RUN_STARTED']]);
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $events = $this->store->followThread($this->thread, 1, pollMilliseconds: 100, idleMilliseconds: 1000);

    expect(iterator_to_array($events))->toBeEmpty()
        ->and($events->getReturn())->toBe(['offset' => 1, 'live' => true]);

    Sleep::assertSleptTimes(10);
    expect($queries)->toBe(1 + 11 * 3);
});

it('records a cancellation in the thread stream', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);
    $this->store->append('run-1', [['type' => 'RUN_STARTED']]);

    expect($this->store->cancel('run-1', ['type' => 'RUN_CANCELLED']))->toBeTrue()
        ->and($this->store->cancel('run-1', ['type' => 'RUN_CANCELLED']))->toBeFalse()
        ->and($this->store->status('run-1'))->toBe(RunStatus::Cancelled)
        ->and($this->store->readThread($this->thread, after: 1))->toBe([['sequence' => 2, 'payload' => ['type' => 'RUN_CANCELLED']]]);
});

it('fails a run past its timeout and frees its thread', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);

    $this->travel(31)->seconds();

    expect($this->store->liveRun($this->thread))->toBeNull()
        ->and($this->store->status('run-1'))->toBe(RunStatus::Failed)
        ->and($this->store->claim($this->thread, 'run-2', 30))->toBeTrue();
});

it('reports a stale run as failed when its status is read', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);

    $this->travel(31)->seconds();

    expect($this->store->status('run-1'))->toBe(RunStatus::Failed)
        ->and(Run::query()->findOrFail('run-1')->thread_lock)->toBe('released:run-1');
});

it('leaves a stale run alone when another process finished it first', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);

    $this->travel(31)->seconds();

    Run::retrieved(function (): void {
        Run::flushEventListeners();

        Run::query()->whereKey('run-1')->update(['finished_at' => now(), 'status' => RunStatus::Completed]);
    });

    expect($this->store->status('run-1'))->toBe(RunStatus::Queued)
        ->and(ThreadEvent::query()->count())->toBe(0)
        ->and(Run::query()->findOrFail('run-1')->status)->toBe(RunStatus::Completed);
});

it('never expires a run without a timeout', function (): void {
    $this->store->claim($this->thread, 'run-1', 0);

    $this->travel(1)->day();

    expect($this->store->status('run-1'))->toBe(RunStatus::Queued)
        ->and(Run::query()->findOrFail('run-1')->expires_at)->toBeNull()
        ->and($this->store->liveRun($this->thread))->toBeInstanceOf(RunState::class);
});

it('knows which messages a completed run answered', function (): void {
    $this->store->claim($this->thread, 'run-1', 30, 'm1');

    expect($this->store->hasAnswered($this->thread, 'm1'))->toBeFalse();

    $this->store->finish('run-1', RunStatus::Completed);

    expect($this->store->hasAnswered($this->thread, 'm1'))->toBeTrue()
        ->and($this->store->hasAnswered($this->thread, 'm2'))->toBeFalse()
        ->and($this->store->hasAnswered(new Thread('web', 'user:7', 'thread-2', directMessage: true, bot: 'support'), 'm1'))->toBeFalse();
});

it('describes the live run of a thread', function (): void {
    expect($this->store->liveRun($this->thread))->toBeNull();

    $this->store->claim($this->thread, 'run-1', 30);

    expect($this->store->liveRun($this->thread))->toEqual(new RunState('run-1', 0));

    $this->store->append('run-1', [['type' => 'RUN_STARTED']]);

    expect($this->store->liveRun($this->thread))->toEqual(new RunState('run-1', 0));
});

it('replays a run without events from the thread tail', function (): void {
    $this->store->claim($this->thread, 'run-1', 30);
    $this->store->append('run-1', [['type' => 'RUN_STARTED'], ['type' => 'RUN_FINISHED']]);
    $this->store->finish('run-1', RunStatus::Completed);
    $this->store->claim($this->thread, 'run-2', 30);
    $this->store->appendPrompt('run-2', 'm2', []);

    expect($this->store->liveRun($this->thread))->toEqual(new RunState('run-2', 2, 'm2'));
});

it('reports a run that does not exist', function (string $method, array $arguments): void {
    $this->store->{$method}('missing', ...$arguments);
})->with([
    'append' => ['append', [[]]],
    'start' => ['start', [30]],
    'status' => ['status', []],
])->throws(ConverseException::class, 'Run [missing] does not exist.');
