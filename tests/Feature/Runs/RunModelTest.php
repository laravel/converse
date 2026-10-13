<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Enums\ThreadType;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Models\Thread;
use Laravel\Converse\Models\ThreadEvent;

beforeEach(function (): void {
    $this->thread = Thread::query()->create([
        'bot' => 'support',
        'connection' => 'web',
        'external_id' => 'user%3A7:thread-1',
        'channel' => 'user:7',
        'type' => ThreadType::DirectMessage,
    ]);
});

afterEach(function (): void {
    ConverseManager::useThreadModel(Thread::class);
    ConverseManager::useRunModel(Run::class);
    ConverseManager::useThreadEventModel(ThreadEvent::class);
});

function startRun(Thread $thread, string $id, RunStatus $status = RunStatus::Running, int $timeout = 30, ?DateTimeInterface $expiresAt = null): Run
{
    return ConverseManager::runModel()::query()->create([
        'id' => $id,
        'thread_id' => $thread->id,
        'thread_lock' => $status->isFinished() ? Run::releasedLockFor($id) : Run::threadLockFor($thread->id),
        'status' => $status,
        'expires_at' => $expiresAt ?? ($timeout > 0 ? now()->addSeconds($timeout) : null),
    ]);
}

function threadEvent(Thread $thread, int $sequence, string $runId): ThreadEvent
{
    return ConverseManager::threadEventModel()::query()->create(['thread_id' => $thread->id, 'run_id' => $runId, 'sequence' => $sequence, 'payload' => '{}']);
}

it('stores a run with its events in sequence order', function (): void {
    $run = startRun($this->thread, 'run-1');

    $this->thread->events()->createMany([
        ['run_id' => 'run-1', 'sequence' => 2, 'payload' => '{"type":"TEXT_MESSAGE_CONTENT"}'],
        ['run_id' => 'run-1', 'sequence' => 1, 'payload' => '{"type":"RUN_STARTED"}'],
    ]);

    $run = Run::query()->findOrFail('run-1');

    expect($run->status)->toBe(RunStatus::Running)
        ->and($run->expires_at)->toBeInstanceOf(DateTimeImmutable::class)
        ->and($run->finished_at)->toBeNull()
        ->and($run->thread->is($this->thread))->toBeTrue()
        ->and($this->thread->runs()->sole()->is($run))->toBeTrue()
        ->and($run->events->pluck('sequence')->all())->toBe([1, 2])
        ->and($run->events->first()->run->is($run))->toBeTrue()
        ->and($run->events->first()->thread->is($this->thread))->toBeTrue()
        ->and($run->events->first()->created_at)->toBeInstanceOf(DateTimeImmutable::class);
});

it('orders the events of every run on a thread in one sequence', function (): void {
    startRun($this->thread, 'run-1', RunStatus::Completed);
    startRun($this->thread, 'run-2');

    threadEvent($this->thread, 2, 'run-2');
    threadEvent($this->thread, 1, 'run-1');

    expect($this->thread->events->pluck('run_id', 'sequence')->all())->toBe([1 => 'run-1', 2 => 'run-2'])
        ->and(Thread::query()->findOrFail($this->thread->id)->last_event_sequence)->toBe(0);
});

it('lets the database refuse a second live run on a thread', function (): void {
    startRun($this->thread, 'run-1');

    DB::transaction(fn (): Run => startRun($this->thread, 'run-2'));
})->throws(UniqueConstraintViolationException::class);

it('keeps any number of finished runs on a thread', function (): void {
    startRun($this->thread, 'run-1', RunStatus::Completed);
    startRun($this->thread, 'run-2', RunStatus::Cancelled);
    startRun($this->thread, 'run-3');

    expect(Run::query()->count())->toBe(3);
});

it('refuses a duplicate sequence number in a thread', function (): void {
    startRun($this->thread, 'run-1', RunStatus::Completed);
    startRun($this->thread, 'run-2');

    threadEvent($this->thread, 1, 'run-1');

    DB::transaction(fn (): ThreadEvent => threadEvent($this->thread, 1, 'run-2'));
})->throws(UniqueConstraintViolationException::class);

it('numbers each thread from its own sequence', function (): void {
    $other = Thread::query()->create(['bot' => 'support', 'connection' => 'web', 'external_id' => 'user%3A8:a', 'channel' => 'user:8', 'type' => ThreadType::DirectMessage]);

    startRun($this->thread, 'run-1');
    startRun($other, 'run-2');

    threadEvent($this->thread, 1, 'run-1');
    threadEvent($other, 1, 'run-2');

    expect(ThreadEvent::query()->count())->toBe(2);
});

it('scopes live and stale runs', function (): void {
    $other = Thread::query()->create(['bot' => 'support', 'connection' => 'web', 'external_id' => 'user%3A8:a', 'channel' => 'user:8', 'type' => ThreadType::DirectMessage]);
    $forever = Thread::query()->create(['bot' => 'support', 'connection' => 'web', 'external_id' => 'user%3A9:a', 'channel' => 'user:9', 'type' => ThreadType::DirectMessage]);

    startRun($this->thread, 'fresh');
    startRun($other, 'expired', expiresAt: now()->subSecond());
    startRun($forever, 'unleased', timeout: 0);
    startRun($this->thread, 'completed', RunStatus::Completed, expiresAt: now()->subDay());

    expect(Run::query()->live()->pluck('id')->sort()->values()->all())->toBe(['expired', 'fresh', 'unleased'])
        ->and(Run::query()->stale()->pluck('id')->all())->toBe(['expired']);
});

it('deletes runs and their events with their thread', function (): void {
    startRun($this->thread, 'run-1');
    threadEvent($this->thread, 1, 'run-1');

    $this->thread->delete();

    expect(Run::query()->count())->toBe(0)
        ->and(ThreadEvent::query()->count())->toBe(0);
});

it('deletes the events of a deleted run', function (): void {
    startRun($this->thread, 'run-1', RunStatus::Completed);
    startRun($this->thread, 'run-2');
    threadEvent($this->thread, 1, 'run-1');
    threadEvent($this->thread, 2, 'run-2');

    Run::query()->findOrFail('run-1')->delete();

    expect(ThreadEvent::query()->pluck('run_id')->all())->toBe(['run-2']);
});

it('refuses an event without a run', function (): void {
    DB::transaction(fn () => ThreadEvent::query()->create(['thread_id' => $this->thread->id, 'sequence' => 1, 'payload' => '{}']));
})->throws(QueryException::class);

it('stores runs through swapped custom models', function (): void {
    ConverseManager::useRunModel(RunModelTestRun::class);
    ConverseManager::useThreadEventModel(RunModelTestEvent::class);

    startRun($this->thread, 'run-1');
    threadEvent($this->thread, 1, 'run-1');

    expect($this->thread->runs()->sole())->toBeInstanceOf(RunModelTestRun::class)
        ->and($this->thread->events()->sole())->toBeInstanceOf(RunModelTestEvent::class)
        ->and(RunModelTestEvent::query()->sole()->run)->toBeInstanceOf(RunModelTestRun::class);
});

it('uses the converse storage connection', function (): void {
    config()->set('database.connections.converse-testing', config('database.connections.'.config('database.default')));
    config()->set('converse.storage.connection', 'converse-testing');

    expect((new Run)->getConnectionName())->toBe('converse-testing')
        ->and((new ThreadEvent)->getConnectionName())->toBe('converse-testing');
});

class RunModelTestRun extends Run {}

class RunModelTestEvent extends ThreadEvent {}
