<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Enums\ThreadType;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Models\RunEvent;
use Laravel\Converse\Models\Thread;

beforeEach(function (): void {
    $this->thread = Thread::query()->create([
        'bot' => 'support',
        'connection' => 'web',
        'external_id' => 'user%3A7:thread-1',
        'type' => ThreadType::DirectMessage,
    ]);
});

afterEach(function (): void {
    ConverseManager::useThreadModel(Thread::class);
    ConverseManager::useRunModel(Run::class);
    ConverseManager::useRunEventModel(RunEvent::class);
});

function startRun(Thread $thread, string $id, RunStatus $status = RunStatus::Running, int $timeout = 30, ?DateTimeInterface $expiresAt = null): Run
{
    return ConverseManager::runModel()::query()->create([
        'id' => $id,
        'thread_id' => $thread->id,
        'thread_lock' => $status->finished() ? Run::releasedLockFor($id) : Run::threadLockFor($thread->id),
        'status' => $status,
        'stream_version' => 1,
        'expires_at' => $expiresAt ?? now()->addSeconds($timeout),
        'timeout_seconds' => $timeout,
    ]);
}

it('stores a run with its events in sequence order', function (): void {
    $run = startRun($this->thread, 'run-1');

    $run->events()->createMany([
        ['sequence' => 2, 'payload' => '{"type":"TEXT_MESSAGE_CONTENT"}'],
        ['sequence' => 1, 'payload' => '{"type":"RUN_STARTED"}'],
    ]);

    $run = Run::query()->findOrFail('run-1');

    expect($run->status)->toBe(RunStatus::Running)
        ->and($run->expires_at)->toBeInstanceOf(DateTimeImmutable::class)
        ->and($run->finished_at)->toBeNull()
        ->and($run->thread->is($this->thread))->toBeTrue()
        ->and($this->thread->runs()->sole()->is($run))->toBeTrue()
        ->and($run->events->pluck('sequence')->all())->toBe([1, 2])
        ->and($run->events->first()->run->is($run))->toBeTrue()
        ->and($run->events->first()->created_at)->toBeInstanceOf(DateTimeImmutable::class);
});

it('lets the database refuse a second live run on a thread', function (): void {
    startRun($this->thread, 'run-1');

    startRun($this->thread, 'run-2');
})->throws(UniqueConstraintViolationException::class);

it('keeps any number of finished runs on a thread', function (): void {
    startRun($this->thread, 'run-1', RunStatus::Completed);
    startRun($this->thread, 'run-2', RunStatus::Cancelled);
    startRun($this->thread, 'run-3');

    expect(Run::query()->count())->toBe(3);
});

it('refuses a duplicate sequence number in a run', function (): void {
    $run = startRun($this->thread, 'run-1');

    $run->events()->create(['sequence' => 1, 'payload' => '{}']);
    $run->events()->create(['sequence' => 1, 'payload' => '{}']);
})->throws(UniqueConstraintViolationException::class);

it('scopes live and stale runs', function (): void {
    $other = Thread::query()->create(['bot' => 'support', 'connection' => 'web', 'external_id' => 'user%3A8:a', 'type' => ThreadType::DirectMessage]);
    $forever = Thread::query()->create(['bot' => 'support', 'connection' => 'web', 'external_id' => 'user%3A9:a', 'type' => ThreadType::DirectMessage]);

    startRun($this->thread, 'fresh');
    startRun($other, 'expired', expiresAt: now()->subSecond());
    startRun($forever, 'unleased', timeout: 0, expiresAt: now()->subDay());
    startRun($this->thread, 'completed', RunStatus::Completed, expiresAt: now()->subDay());

    expect(Run::query()->live()->pluck('id')->sort()->values()->all())->toBe(['expired', 'fresh', 'unleased'])
        ->and(Run::query()->stale()->pluck('id')->all())->toBe(['expired']);
});

it('deletes runs and their events with their thread', function (): void {
    startRun($this->thread, 'run-1')->events()->create(['sequence' => 1, 'payload' => '{}']);

    $this->thread->delete();

    expect(Run::query()->count())->toBe(0)
        ->and(RunEvent::query()->count())->toBe(0);
});

it('stores runs through swapped custom models', function (): void {
    ConverseManager::useRunModel(RunModelTestRun::class);
    ConverseManager::useRunEventModel(RunModelTestEvent::class);

    startRun($this->thread, 'run-1')->events()->create(['sequence' => 1, 'payload' => '{}']);

    expect($this->thread->runs()->sole())->toBeInstanceOf(RunModelTestRun::class)
        ->and(RunModelTestEvent::query()->sole()->run)->toBeInstanceOf(RunModelTestRun::class);
});

it('uses the converse storage connection', function (): void {
    config()->set('converse.storage.connection', 'converse-testing');

    expect((new Run)->getConnectionName())->toBe('converse-testing')
        ->and((new RunEvent)->getConnectionName())->toBe('converse-testing');
});

class RunModelTestRun extends Run {}

class RunModelTestEvent extends RunEvent {}
