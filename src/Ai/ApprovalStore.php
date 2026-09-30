<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Illuminate\Contracts\Cache\Repository;
use Laravel\Converse\Concerns\BuildsCacheKeys;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Thread;

class ApprovalStore
{
    use BuildsCacheKeys;

    public function __construct(protected Repository $cache, protected ThreadCoordinator $coordinator) {}

    public function put(string $token, ApprovalContinuation $continuation): void
    {
        $seconds = (int) config('converse.processing.approval_ttl');

        $this->cache->put($this->cacheKey('approval', null, $token), $continuation, $seconds);
        $this->cache->put($this->pendingKey($continuation->bot(), $continuation->threadId()), $token, $seconds);
    }

    public function pending(Thread $thread): ?string
    {
        $token = $this->cache->get($this->pendingKey($thread->bot(), $thread->encode()));

        return is_string($token) ? $token : null;
    }

    public function consume(string $token, Thread $thread, string $user): ?ApprovalContinuation
    {
        return $this->coordinator->withLock($this->cacheKey('approval-lock', null, $token), function () use ($token, $thread, $user): ?ApprovalContinuation {
            $key = $this->cacheKey('approval', null, $token);
            $continuation = $this->cache->get($key);

            if (! $continuation instanceof ApprovalContinuation || ! $continuation->belongsTo($thread, $user)) {
                return null;
            }

            $this->cache->forget($key);
            $this->cache->forget($this->pendingKey($continuation->bot(), $continuation->threadId()));

            return $continuation;
        });
    }

    protected function pendingKey(?string $bot, string $threadId): string
    {
        return $this->cacheKey('pending-approval', $bot, $threadId);
    }
}
