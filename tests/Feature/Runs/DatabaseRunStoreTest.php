<?php

declare(strict_types=1);

use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Exceptions\RunNoLongerLiveException;
use Laravel\Converse\Exceptions\RunNotFoundException;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Models\RunEvent;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\RunState;
use Laravel\Converse\Storage\DatabaseRunStore;
use Laravel\Converse\Thread;

beforeEach(function (): void {
    $this->store = app(RunStore::class);
    $this->thread = new Thread('web', 'user:7', 'thread-1', directMessage: true, bot: 'support');
});

it('is bound as the database run store', function (): void {
    expect($this->store)->toBeInstanceOf(DatabaseRunStore::class);
});

it('claims a thread, appends events and finishes', function (): void {
    expect($this->store->claim($this->thread, 'run-1', 1, 30))->toBeTrue()
        ->and($this->store->append('run-1', [['type' => 'RUN_STARTED'], ['type' => 'TEXT_MESSAGE_CONTENT', 'delta' => 'Hi']]))->toBe(2)
        ->and($this->store->append('run-1', [['type' => 'RUN_FINISHED']]))->toBe(3)
        ->and($this->store->lastSequence('run-1'))->toBe(3)
        ->and($this->store->read('run-1', after: 1))->toBe([
            ['sequence' => 2, 'payload' => ['type' => 'TEXT_MESSAGE_CONTENT', 'delta' => 'Hi']],
            ['sequence' => 3, 'payload' => ['type' => 'RUN_FINISHED']],
        ])
        ->and($this->store->read('run-1', after: 0, limit: 1))->toHaveCount(1);

    $this->store->finish('run-1', RunStatus::Completed);

    $run = Run::query()->findOrFail('run-1');

    expect($this->store->status('run-1'))->toBe(RunStatus::Completed)
        ->and($run->claim)->toBe('run:run-1')
        ->and($run->finished_at)->not->toBeNull()
        ->and($run->thread->external_id)->toBe($this->thread->externalId())
        ->and($run->thread->isDirectMessage())->toBeTrue();
});

it('refuses a second live run on the same thread', function (): void {
    $this->store->claim($this->thread, 'run-1', 1, 30);

    expect($this->store->claim($this->thread, 'run-2', 1, 30))->toBeFalse()
        ->and(Run::query()->count())->toBe(1);
});

it('claims the thread again once its run finishes', function (): void {
    $this->store->claim($this->thread, 'run-1', 1, 30);
    $this->store->finish('run-1', RunStatus::Completed);

    expect($this->store->claim($this->thread, 'run-2', 1, 30))->toBeTrue();
});

it('keeps threads with the same conversation apart across connections', function (): void {
    $this->store->claim($this->thread, 'run-1', 1, 30);

    expect($this->store->claim(new Thread('admin', 'user:7', 'thread-1', directMessage: true, bot: 'support'), 'run-2', 1, 30))->toBeTrue();
});

it('refuses events after the run finishes', function (): void {
    $this->store->claim($this->thread, 'run-1', 1, 30);
    $this->store->append('run-1', [['type' => 'RUN_STARTED']]);
    $this->store->finish('run-1', RunStatus::Completed);

    expect(fn () => $this->store->append('run-1', [['type' => 'late']]))
        ->toThrow(RunNoLongerLiveException::class, 'Run [run-1] has finished and takes no more events.')
        ->and($this->store->lastSequence('run-1'))->toBe(1);
});

it('refuses events from a run that lost its thread', function (): void {
    $this->store->claim($this->thread, 'run-1', 1, 30);

    Run::query()->whereKey('run-1')->update(['claim' => 'run:run-1']);

    expect(fn () => $this->store->append('run-1', [['type' => 'late']]))
        ->toThrow(RunNoLongerLiveException::class, 'Run [run-1] no longer holds its thread and takes no more events.')
        ->and($this->store->begin('run-1'))->toBeFalse();
});

it('lets the first finished status stand', function (): void {
    $this->store->claim($this->thread, 'run-1', 1, 30);

    $this->store->finish('run-1', RunStatus::Failed);
    $this->store->finish('run-1', RunStatus::Completed);

    expect($this->store->status('run-1'))->toBe(RunStatus::Failed);
});

it('only finishes a run with a finished status', function (): void {
    $this->store->claim($this->thread, 'run-1', 1, 30, RunStatus::Queued);

    expect(fn () => $this->store->finish('run-1', RunStatus::Running))
        ->toThrow(InvalidArgumentException::class, 'Run status [running] does not finish a run.')
        ->and($this->store->status('run-1'))->toBe(RunStatus::Queued)
        ->and(Run::query()->findOrFail('run-1')->claim)->toBe(Run::liveClaim(ThreadModel::query()->sole()->id));
});

it('stamps the stream version the run is written in', function (): void {
    $this->store->claim($this->thread, 'run-1', 7, 30);

    expect($this->store->liveRun($this->thread)?->streamVersion)->toBe(7);
});

it('begins a claimed run and renews its lease', function (): void {
    $this->store->claim($this->thread, 'run-1', 1, 30, RunStatus::Queued);

    $this->travel(20)->seconds();

    expect($this->store->begin('run-1'))->toBeTrue()
        ->and($this->store->status('run-1'))->toBe(RunStatus::Running)
        ->and(Run::query()->findOrFail('run-1')->expires_at->timestamp)->toBe(now()->addSeconds(30)->timestamp);
});

it('does not begin a finished run', function (): void {
    $this->store->claim($this->thread, 'run-1', 1, 30);
    $this->store->finish('run-1', RunStatus::Cancelled);

    expect($this->store->begin('run-1'))->toBeFalse();
});

it('renews the lease on every append, even an empty one', function (): void {
    $this->store->claim($this->thread, 'run-1', 1, 30);

    $this->travel(20)->seconds();

    expect($this->store->append('run-1', []))->toBe(0)
        ->and(RunEvent::query()->count())->toBe(0)
        ->and(Run::query()->findOrFail('run-1')->expires_at->timestamp)->toBe(now()->addSeconds(30)->timestamp);
});

it('fails a run whose lease ran out and frees its thread', function (): void {
    $this->store->claim($this->thread, 'run-1', 1, 30);

    $this->travel(31)->seconds();

    expect($this->store->liveRun($this->thread))->toBeNull()
        ->and($this->store->status('run-1'))->toBe(RunStatus::Failed)
        ->and($this->store->claim($this->thread, 'run-2', 1, 30))->toBeTrue();
});

it('reports a stale run as failed when its status is read', function (): void {
    $this->store->claim($this->thread, 'run-1', 1, 30);

    $this->travel(31)->seconds();

    expect($this->store->status('run-1'))->toBe(RunStatus::Failed)
        ->and(Run::query()->findOrFail('run-1')->claim)->toBe('run:run-1');
});

it('never expires a run without a lease', function (): void {
    $this->store->claim($this->thread, 'run-1', 1, 0);

    $this->travel(1)->day();

    expect($this->store->status('run-1'))->toBe(RunStatus::Running)
        ->and($this->store->liveRun($this->thread))->toBeInstanceOf(RunState::class);
});

it('describes the live run of a thread', function (): void {
    expect($this->store->liveRun($this->thread))->toBeNull();

    $this->store->claim($this->thread, 'run-1', 1, 30);
    $this->store->append('run-1', [['type' => 'RUN_STARTED']]);

    expect($this->store->liveRun($this->thread))->toEqual(new RunState('run-1', RunStatus::Running, 1, 1));
});

it('reports a run that does not exist', function (string $method): void {
    $this->store->{$method}('missing', ...($method === 'append' ? [[]] : []));
})->with(['append', 'begin', 'lastSequence', 'status'])->throws(RunNotFoundException::class, 'Run [missing] does not exist.');
