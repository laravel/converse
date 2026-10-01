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

    public function wasProcessed(Thread $thread, string $eventId): bool
    {
        return $this->store()->has($this->key('dedupe', $thread->bot(), $thread->connection(), $eventId));
    }

    public function markProcessed(Thread $thread, string $eventId): void
    {
        $this->store()->put($this->key('dedupe', $thread->bot(), $thread->connection(), $eventId), true, $this->dedupeSeconds());
    }

    protected function lock(Thread $thread): Lock
    {
        return $this->lockProvider()->lock($this->threadKey('lock', $thread), $this->lockSeconds());
    }

    public function withThreadLock(Thread $thread, Closure $callback): mixed
    {
        return $this->lock($thread)->block($this->waitSeconds(), $callback);
    }

    public function withConcurrencyLock(Thread $thread, Closure $callback): mixed
    {
        return $this->blocking($this->threadKey('concurrency-lock', $thread), $callback);
    }

    public function isScheduled(Thread $thread): bool
    {
        return $this->store()->has($this->threadKey('scheduled', $thread));
    }

    public function markScheduled(Thread $thread, int $debounce): void
    {
        $this->store()->put($this->threadKey('scheduled', $thread), $this->arrivals($thread), $this->coordinationSeconds($debounce));
    }

    public function scheduledArrivals(Thread $thread): ?int
    {
        return $this->counter($this->threadKey('scheduled', $thread));
    }

    public function markArrival(Thread $thread): void
    {
        $this->store()->put($this->threadKey('arrival', $thread), $this->arrivals($thread) + 1, $this->coordinationSeconds());
    }

    public function arrivals(Thread $thread): int
    {
        return $this->counter($this->threadKey('arrival', $thread)) ?? 0;
    }

    public function clearScheduled(Thread $thread): void
    {
        $this->store()->forget($this->threadKey('scheduled', $thread));
    }

    public function failures(Thread $thread): int
    {
        return $this->counter($this->threadKey('failure', $thread)) ?? 0;
    }

    public function markFailure(Thread $thread): int
    {
        $failures = $this->failures($thread) + 1;

        $this->store()->put($this->threadKey('failure', $thread), $failures, $this->coordinationSeconds());

        return $failures;
    }

    public function clearFailure(Thread $thread): void
    {
        $this->store()->forget($this->threadKey('failure', $thread));
    }

    public function isSteered(Thread $thread): bool
    {
        return $this->store()->has($this->threadKey('steer', $thread));
    }

    public function markSteered(Thread $thread): void
    {
        $this->store()->put($this->threadKey('steer', $thread), true, $this->coordinationSeconds());
    }

    public function clearSteered(Thread $thread): void
    {
        $this->store()->forget($this->threadKey('steer', $thread));
    }

    public function withMetaLock(Thread $thread, Closure $callback): mixed
    {
        return $this->blocking($this->threadKey('meta-lock', $thread), $callback);
    }

    public function putApproval(string $token, ApprovalContinuation $continuation): void
    {
        $seconds = (int) config('converse.processing.approval_ttl');

        $this->store()->put($this->cacheKey('approval', $token), $continuation, $seconds);
        $this->store()->put($this->pendingApprovalKey($continuation), $token, $seconds);
    }

    public function pendingApproval(Thread $thread): ?string
    {
        $token = $this->store()->get($this->threadKey('pending-approval', $thread));

        return is_string($token) ? $token : null;
    }

    public function consumeApproval(string $token, Thread $thread, string $user): ?ApprovalContinuation
    {
        return $this->blocking($this->cacheKey('approval-lock', $token), function () use ($token, $thread, $user): ?ApprovalContinuation {
            $cacheKey = $this->cacheKey('approval', $token);
            $continuation = $this->store()->get($cacheKey);

            if (! $continuation instanceof ApprovalContinuation
                || $continuation->bot() !== $thread->bot()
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

    protected function blocking(string $key, Closure $callback): mixed
    {
        return $this->lockProvider()->lock($key, $this->lockSeconds())->block($this->waitSeconds(), $callback);
    }

    protected function pendingApprovalKey(ApprovalContinuation $continuation): string
    {
        return $this->key('pending-approval', $continuation->bot(), $continuation->threadId());
    }

    protected function threadKey(string $prefix, Thread $thread): string
    {
        return $this->key($prefix, $thread->bot(), $thread->encode());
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
