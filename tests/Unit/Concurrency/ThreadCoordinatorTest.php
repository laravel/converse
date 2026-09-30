<?php

declare(strict_types=1);

use Illuminate\Contracts\Cache\LockTimeoutException;
use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\Ai\ApprovalStore;
use Laravel\Converse\Approval;
use Laravel\Converse\ApprovalTool;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

it('records processed events per driver and event id', function (): void {
    $coordination = app(ThreadCoordinator::class);

    $coordination->markProcessed(new Thread('telegram', 'C1', bot: 'support'), 'e1');

    expect($coordination->wasProcessed(new Thread('telegram', 'C1', bot: 'support'), 'e1'))->toBeTrue()
        ->and($coordination->wasProcessed(new Thread('slack', 'C1', bot: 'support'), 'e1'))->toBeFalse();
});

it('keeps processed events for the configured dedupe window', function (): void {
    config()->set('converse.processing.dedupe_ttl', 3600);

    $coordination = app(ThreadCoordinator::class);
    $coordination->markProcessed(new Thread('telegram', 'C1', bot: 'support'), 'e1');

    $this->travel(1200)->seconds();

    expect($coordination->wasProcessed(new Thread('telegram', 'C1', bot: 'support'), 'e1'))->toBeTrue();

    $this->travel(3600)->seconds();

    expect($coordination->wasProcessed(new Thread('telegram', 'C1', bot: 'support'), 'e1'))->toBeFalse();
});

it('isolates processed events between bots', function (): void {
    $coordination = app(ThreadCoordinator::class);

    $coordination->markProcessed(new Thread('telegram', 'C1', bot: 'support'), 'e1');

    expect($coordination->wasProcessed(new Thread('telegram', 'C1', bot: 'support'), 'e1'))->toBeTrue()
        ->and($coordination->wasProcessed(new Thread('telegram', 'C1', bot: 'sales'), 'e1'))->toBeFalse();
});

it('provides a per-bot thread lock for serialized work', function (): void {
    config()->set('converse.processing.lock_wait', 0);

    $coordination = app(ThreadCoordinator::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $coordination->withThreadLock($thread->withBot('support'), function () use ($coordination, $thread): void {
        expect(fn () => $coordination->withThreadLock($thread->withBot('support'), fn (): bool => true))->toThrow(LockTimeoutException::class)
            ->and($coordination->withThreadLock($thread->withBot('sales'), fn (): bool => true))->toBeTrue();
    });

    expect($coordination->withThreadLock($thread->withBot('support'), fn (): bool => true))->toBeTrue();
});

it('binds approval continuations and consumes them once', function (): void {
    $coordination = app(ThreadCoordinator::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $continuation = new ApprovalContinuation(
        'support',
        $thread->encode(),
        'U1',
        new Message($thread, 'Hello', new User('U1'), new DateTimeImmutable),
        'conversation-one',
        new Approval('secret', [new ApprovalTool('approval-one', 'refund', [])]),
        new SentMessage($thread, 'M1'),
    );
    app(ApprovalStore::class)->put('secret', $continuation);

    expect(app(ApprovalStore::class)->consume('secret', $thread->withBot('support'), 'U2'))->toBeNull()
        ->and(app(ApprovalStore::class)->consume('secret', $thread->withBot('support'), 'U1'))->toEqual($continuation)
        ->and(app(ApprovalStore::class)->consume('secret', $thread->withBot('support'), 'U1'))->toBeNull();
});

it('coordinates threads when processing values arrive from the environment as strings', function (): void {
    config()->set('converse.processing', [
        'debounce' => '2',
        'timeout' => '120',
        'lock_ttl' => '90',
        'lock_wait' => '60',
        'approval_ttl' => '3600',
    ]);

    $coordination = app(ThreadCoordinator::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $continuation = new ApprovalContinuation(
        'support',
        $thread->encode(),
        'U1',
        new Message($thread, 'Hello', new User('U1'), new DateTimeImmutable),
        'conversation-one',
        new Approval('secret', [new ApprovalTool('approval-one', 'refund', [])]),
        new SentMessage($thread, 'M1'),
    );

    $coordination->withThreadLock($thread->withBot('support'), function () use ($continuation, $thread): void {
        app(ApprovalStore::class)->put('secret', $continuation);

        expect(app(ApprovalStore::class)->consume('secret', $thread->withBot('support'), 'U1'))->toEqual($continuation);
    });
});

it('uses the configured cache store', function (): void {
    config()->set('cache.stores.dedicated', ['driver' => 'array']);
    config()->set('converse.cache.store', 'dedicated');

    $coordination = app(ThreadCoordinator::class);
    $coordination->markProcessed(new Thread('telegram', 'C1', bot: 'support'), 'e1');

    expect($coordination->wasProcessed(new Thread('telegram', 'C1', bot: 'support'), 'e1'))->toBeTrue();

    config()->set('converse.cache.store', 'array');

    expect(app(ThreadCoordinator::class)->wasProcessed(new Thread('telegram', 'C1', bot: 'support'), 'e1'))->toBeFalse();
});

it('counts arrivals on a cache store that returns numerics as strings', function (): void {
    config()->set('converse.cache.store', 'redis');
    config()->set('database.redis.cache.database', 14);

    try {
        cache()->store('redis')->clear();
    } catch (Throwable) {
        $this->markTestSkipped('Redis is unavailable.');
    }

    $coordination = app(ThreadCoordinator::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $coordination->markArrival($thread->withBot('demo'));
    $coordination->markScheduled($thread->withBot('demo'), 0);

    expect($coordination->isScheduled($thread->withBot('demo')))->toBeTrue()
        ->and($coordination->arrivals($thread->withBot('demo')))->toBe(1)
        ->and($coordination->scheduledArrivals($thread->withBot('demo')))->toBe(1);

    $coordination->markArrival($thread->withBot('demo'));

    expect($coordination->arrivals($thread->withBot('demo')))->toBe(2)
        ->and($coordination->scheduledArrivals($thread->withBot('demo')))->toBe(1);
});

it('keeps bots apart when a name carries the key separator', function (): void {
    $coordination = app(ThreadCoordinator::class);

    $coordination->markProcessed(new Thread('c', 'C1', bot: 'a:b'), 'e1');

    expect($coordination->wasProcessed(new Thread('c', 'C1', bot: 'a:b'), 'e1'))->toBeTrue()
        ->and($coordination->wasProcessed(new Thread('b:c', 'C1', bot: 'a'), 'e1'))->toBeFalse();
});

it('never hands out a thread lock that cannot expire', function (): void {
    config()->set('converse.processing.lock_ttl', 0);
    config()->set('converse.processing.lock_wait', 0);

    $coordination = app(ThreadCoordinator::class);
    $thread = new Thread('telegram', 'C1', 'T1')->withBot('support');

    $coordination->withThreadLock($thread, function () use ($coordination, $thread): void {
        $this->travel(3600)->seconds();

        expect($coordination->withThreadLock($thread, fn (): bool => true))->toBeTrue();
    });
});
