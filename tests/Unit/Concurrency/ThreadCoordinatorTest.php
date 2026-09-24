<?php

declare(strict_types=1);

use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

it('records processed events per driver and event id', function (): void {
    $coordination = app(ThreadCoordinator::class);

    $coordination->markProcessed('telegram', 'e1', 'support');

    expect($coordination->wasProcessed('telegram', 'e1', 'support'))->toBeTrue()
        ->and($coordination->wasProcessed('slack', 'e1', 'support'))->toBeFalse();
});

it('keeps processed events for the configured dedupe window', function (): void {
    config()->set('converse.processing.dedupe_ttl', 3600);

    $coordination = app(ThreadCoordinator::class);
    $coordination->markProcessed('telegram', 'e1', 'support');

    $this->travel(1200)->seconds();

    expect($coordination->wasProcessed('telegram', 'e1', 'support'))->toBeTrue();

    $this->travel(3600)->seconds();

    expect($coordination->wasProcessed('telegram', 'e1', 'support'))->toBeFalse();
});

it('isolates processed events between bots', function (): void {
    $coordination = app(ThreadCoordinator::class);

    $coordination->markProcessed('telegram', 'e1', 'support');

    expect($coordination->wasProcessed('telegram', 'e1', 'support'))->toBeTrue()
        ->and($coordination->wasProcessed('telegram', 'e1', 'sales'))->toBeFalse();
});

it('provides a per-bot thread lock for serialized work', function (): void {
    $coordination = app(ThreadCoordinator::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    $lock = $coordination->lock('support', $thread);

    expect($lock->get())->toBeTrue()
        ->and($coordination->lock('support', $thread)->get())->toBeFalse()
        ->and($coordination->lock('sales', $thread)->get())->toBeTrue();

    $lock->release();

    expect($coordination->lock('support', $thread)->get())->toBeTrue();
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
        collect(['approval-one']),
        new SentMessage($thread, 'M1'),
    );
    $coordination->putApproval('secret', $continuation);

    expect($coordination->consumeApproval('secret', 'support', $thread, 'U2'))->toBeNull()
        ->and($coordination->consumeApproval('secret', 'support', $thread, 'U1'))->toEqual($continuation)
        ->and($coordination->consumeApproval('secret', 'support', $thread, 'U1'))->toBeNull();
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
        collect(['approval-one']),
        new SentMessage($thread, 'M1'),
    );

    $coordination->lock('support', $thread)->get();
    $coordination->putApproval('secret', $continuation);

    expect($coordination->consumeApproval('secret', 'support', $thread, 'U1'))->toEqual($continuation);
});

it('uses the configured cache store', function (): void {
    config()->set('cache.stores.dedicated', ['driver' => 'array']);
    config()->set('converse.cache.store', 'dedicated');

    $coordination = app(ThreadCoordinator::class);
    $coordination->markProcessed('telegram', 'e1', 'support');

    expect($coordination->wasProcessed('telegram', 'e1', 'support'))->toBeTrue();

    config()->set('converse.cache.store', 'array');

    expect($coordination->wasProcessed('telegram', 'e1', 'support'))->toBeFalse();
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

    $coordination->markArrival('demo', $thread);
    $coordination->markScheduled('demo', $thread, 0);

    expect($coordination->isScheduled('demo', $thread))->toBeTrue()
        ->and($coordination->arrivals('demo', $thread))->toBe(1)
        ->and($coordination->scheduledArrivals('demo', $thread))->toBe(1);

    $coordination->markArrival('demo', $thread);

    expect($coordination->arrivals('demo', $thread))->toBe(2)
        ->and($coordination->scheduledArrivals('demo', $thread))->toBe(1);
});

it('keeps bots apart when a name carries the key separator', function (): void {
    $coordination = app(ThreadCoordinator::class);

    $coordination->markProcessed('c', 'e1', 'a:b');

    expect($coordination->wasProcessed('c', 'e1', 'a:b'))->toBeTrue()
        ->and($coordination->wasProcessed('b:c', 'e1', 'a'))->toBeFalse();
});

it('never hands out a thread lock that cannot expire', function (): void {
    config()->set('converse.processing.lock_ttl', 0);

    $coordination = app(ThreadCoordinator::class);
    $thread = new Thread('telegram', 'C1', 'T1');

    expect($coordination->lock('support', $thread)->get())->toBeTrue();

    $this->travel(3600)->seconds();

    expect($coordination->lock('support', $thread)->get())->toBeTrue();
});
