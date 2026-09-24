<?php

declare(strict_types=1);

namespace Laravel\Converse\Concurrency;

use Closure;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\Exceptions\UnsupportedCacheStoreException;
use Laravel\Converse\Thread;

class ThreadCoordinator
{
    public function __construct(protected Factory $cache) {}

    public function cacheKey(string $prefix, string ...$parts): string
    {
        return $this->key($prefix, null, ...$parts);
    }

    public function wasProcessed(string $connection, string $eventId, string $bot): bool
    {
        return $this->store()->has($this->key('dedupe', $bot, $connection, $eventId));
    }

    public function markProcessed(string $connection, string $eventId, string $bot): void
    {
        $this->store()->put($this->key('dedupe', $bot, $connection, $eventId), true, $this->dedupeSeconds());
    }

    public function lock(string $bot, Thread $thread): Lock
    {
        return $this->lockProvider()->lock($this->threadKey('lock', $bot, $thread), $this->lockSeconds());
    }

    public function withThreadLock(string $bot, Thread $thread, Closure $callback): mixed
    {
        return $this->lock($bot, $thread)->block($this->waitSeconds(), $callback);
    }

    public function withConcurrencyLock(string $bot, Thread $thread, Closure $callback): mixed
    {
        return $this->withLock('concurrency-lock', $bot, $thread, $callback);
    }

    public function isScheduled(string $bot, Thread $thread): bool
    {
        return $this->store()->has($this->threadKey('scheduled', $bot, $thread));
    }

    public function markScheduled(string $bot, Thread $thread, int $debounce): void
    {
        $this->store()->put($this->threadKey('scheduled', $bot, $thread), $this->arrivals($bot, $thread), $this->coordinationSeconds($debounce));
    }

    public function scheduledArrivals(string $bot, Thread $thread): ?int
    {
        return $this->counter($this->threadKey('scheduled', $bot, $thread));
    }

    public function markArrival(string $bot, Thread $thread): void
    {
        $this->store()->put($this->threadKey('arrival', $bot, $thread), $this->arrivals($bot, $thread) + 1, $this->coordinationSeconds());
    }

    public function arrivals(string $bot, Thread $thread): int
    {
        return $this->counter($this->threadKey('arrival', $bot, $thread)) ?? 0;
    }

    public function clearScheduled(string $bot, Thread $thread): void
    {
        $this->store()->forget($this->threadKey('scheduled', $bot, $thread));
    }

    public function failures(string $bot, Thread $thread): int
    {
        return $this->counter($this->threadKey('failure', $bot, $thread)) ?? 0;
    }

    public function markFailure(string $bot, Thread $thread): int
    {
        $failures = $this->failures($bot, $thread) + 1;

        $this->store()->put($this->threadKey('failure', $bot, $thread), $failures, $this->coordinationSeconds());

        return $failures;
    }

    public function clearFailures(string $bot, Thread $thread): void
    {
        $this->store()->forget($this->threadKey('failure', $bot, $thread));
    }

    public function isSteered(string $bot, Thread $thread): bool
    {
        return $this->store()->has($this->threadKey('steer', $bot, $thread));
    }

    public function markSteered(string $bot, Thread $thread): void
    {
        $this->store()->put($this->threadKey('steer', $bot, $thread), true, $this->coordinationSeconds());
    }

    public function clearSteered(string $bot, Thread $thread): void
    {
        $this->store()->forget($this->threadKey('steer', $bot, $thread));
    }

    public function withMetaLock(Thread $thread, ?string $bot, Closure $callback): mixed
    {
        return $this->withLock('meta-lock', $bot, $thread, $callback);
    }

    public function putApproval(string $token, ApprovalContinuation $continuation): void
    {
        $seconds = (int) config('converse.processing.approval_ttl');

        $this->store()->put($this->cacheKey('approval', $token), $continuation, $seconds);
        $this->store()->put($this->pendingApprovalKey($continuation), $token, $seconds);
    }

    public function pendingApproval(string $bot, Thread $thread): ?string
    {
        $token = $this->store()->get($this->threadKey('pending-approval', $bot, $thread));

        return is_string($token) ? $token : null;
    }

    public function consumeApproval(string $token, string $bot, Thread $thread, string $user): ?ApprovalContinuation
    {
        return $this->lockProvider()->lock($this->cacheKey('approval-lock', $token), $this->lockSeconds())->block($this->waitSeconds(), function () use ($token, $bot, $thread, $user): ?ApprovalContinuation {
            $cacheKey = $this->cacheKey('approval', $token);
            $continuation = $this->store()->get($cacheKey);

            if (! $continuation instanceof ApprovalContinuation
                || $continuation->bot() !== $bot
                || $continuation->threadId() !== $thread->encode()
                || ($continuation->user() !== null && $continuation->user() !== $user)) {
                return null;
            }

            $this->store()->forget($cacheKey);
            $this->store()->forget($this->pendingApprovalKey($continuation));

            return $continuation;
        });
    }

    protected function counter(string $key): ?int
    {
        $count = $this->store()->get($key);

        return is_numeric($count) ? (int) $count : null;
    }

    protected function withLock(string $prefix, ?string $bot, Thread $thread, Closure $callback): mixed
    {
        return $this->lockProvider()
            ->lock($this->threadKey($prefix, $bot, $thread), $this->lockSeconds())
            ->block($this->waitSeconds(), $callback);
    }

    protected function pendingApprovalKey(ApprovalContinuation $continuation): string
    {
        return $this->key('pending-approval', $continuation->bot(), $continuation->threadId());
    }

    protected function threadKey(string $prefix, ?string $bot, Thread $thread): string
    {
        return $this->key($prefix, $bot, $thread->encode());
    }

    protected function key(string $prefix, ?string $bot, string ...$parts): string
    {
        return "laravel_converse:{$prefix}:".hash('sha256', implode(':', array_map(rawurlencode(...), [$bot ?? '', ...$parts])));
    }

    protected function coordinationSeconds(int $debounce = 0): int
    {
        return $debounce + (int) config('converse.processing.timeout') + $this->lockSeconds();
    }

    protected function dedupeSeconds(): int
    {
        return max(1, (int) config('converse.processing.dedupe_ttl'));
    }

    protected function waitSeconds(): int
    {
        return (int) config('converse.processing.lock_wait');
    }

    protected function lockSeconds(): int
    {
        return max(1, (int) config('converse.processing.lock_ttl'));
    }

    protected function lockProvider(): LockProvider
    {
        $store = $this->store()->getStore();
        $name = config('converse.cache.store') ?? config()->string('cache.default');

        return $store instanceof LockProvider
            ? $store
            : throw new UnsupportedCacheStoreException("The [{$name}] cache store does not support locks.");
    }

    public function store(): Repository
    {
        return $this->cache->store(config('converse.cache.store'));
    }
}
