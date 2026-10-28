<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\InteractsWithTime;
use Illuminate\Support\Str;
use Laravel\Converse\Concerns\BuildsCacheKeys;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Exceptions\ConverseException;
use Laravel\Converse\Http\Controllers\Web\Concerns\RespondsWithoutCaching;
use Laravel\Converse\Http\Requests\Web\WebChatRequest;
use Laravel\Converse\Thread;
use Symfony\Component\HttpFoundation\Response;

/** @internal */
class WebTurnLimiter
{
    use BuildsCacheKeys;
    use InteractsWithTime;
    use RespondsWithoutCaching;

    public function __construct(
        protected RateLimiter $limiter,
        protected RunStore $runs,
        protected ThreadCoordinator $coordinator,
    ) {}

    /**
     * @param  Closure(): bool  $claim
     *
     * @throws HttpResponseException
     */
    public function admit(WebChatRequest $request, Thread $thread, Closure $claim): bool
    {
        if ($this->concurrentTurns($request) === 0) {
            return $this->countAndClaim($request, $claim);
        }

        try {
            return $this->coordinator->withChannelLock($thread, fn (): bool => $this->admitWithinConcurrentTurns($request, $thread, $claim));
        } catch (LockTimeoutException) {
            throw new HttpResponseException($this->tooManyAtOnce());
        }
    }

    /**
     * @throws HttpResponseException
     */
    public function assertWithinLimits(WebChatRequest $request, Thread $thread): void
    {
        $this->assertBelowConcurrentTurns($request, $thread);

        foreach ($this->limits($request) as $limit) {
            if ($this->limiter->tooManyAttempts($this->key($limit), $limit->maxAttempts)) {
                throw new HttpResponseException($this->tooManyTurns($request, $limit));
            }
        }
    }

    public function release(WebChatRequest $request): void
    {
        $this->releaseLimits($this->limits($request));
    }

    /**
     * @param  Closure(): bool  $claim
     */
    protected function admitWithinConcurrentTurns(WebChatRequest $request, Thread $thread, Closure $claim): bool
    {
        $this->assertBelowConcurrentTurns($request, $thread);

        return $this->countAndClaim($request, $claim);
    }

    protected function assertBelowConcurrentTurns(WebChatRequest $request, Thread $thread): void
    {
        $concurrentTurns = $this->concurrentTurns($request);

        if ($concurrentTurns > 0 && $this->runs->otherLiveRunCount($thread) >= $concurrentTurns) {
            throw new HttpResponseException($this->tooManyRunning());
        }
    }

    protected function concurrentTurns(WebChatRequest $request): int
    {
        return $request->driver()->options()->concurrentTurns();
    }

    protected function tooManyRunning(): JsonResponse
    {
        return $this->noStore([
            'message' => 'Too many answers are running at once. Try again once one has finished.',
            'code' => 'concurrent_turn_limit',
        ], 429);
    }

    protected function tooManyAtOnce(): JsonResponse
    {
        return $this->noStore([
            'message' => 'Too many messages. Try again in 1 second.',
            'code' => 'rate_limited',
            'retryAfter' => 1,
        ], 429)->header('Retry-After', '1');
    }

    /**
     * @param  Closure(): bool  $claim
     */
    protected function countAndClaim(WebChatRequest $request, Closure $claim): bool
    {
        $limits = $this->limits($request);

        foreach ($limits as $index => $limit) {
            $hits = $this->limiter->increment($this->key($limit), $limit->decaySeconds);

            if ($hits > $limit->maxAttempts) {
                $this->releaseLimits(array_slice($limits, 0, $index + 1));

                throw new HttpResponseException($this->tooManyTurns($request, $limit));
            }
        }

        $claimed = $claim();

        if (! $claimed) {
            $this->releaseLimits($limits);
        }

        return $claimed;
    }

    /**
     * @return list<Limit>
     */
    protected function limits(WebChatRequest $request): array
    {
        $limiter = $this->limiter->limiter('converse-send');

        if ($limiter === null) {
            return [];
        }

        $limits = $limiter($request);

        if ($limits instanceof Response) {
            throw new HttpResponseException($limits);
        }

        /** @var list<Limit> $limits */
        $limits = Collection::wrap($limits)
            ->filter(fn (mixed $limit): bool => $limit instanceof Limit && ! $limit instanceof Unlimited)
            ->values()
            ->all();

        foreach ($limits as $limit) {
            if ($limit->afterCallback !== null) {
                throw new ConverseException('The [converse-send] rate limiter may not use [after], since Converse counts a turn before the turn has a response.');
            }
        }

        return $limits;
    }

    /**
     * @param  list<Limit>  $limits
     */
    protected function releaseLimits(array $limits): void
    {
        foreach ($limits as $limit) {
            if ($this->limiter->attempts($this->key($limit)) > 0) {
                $this->limiter->decrement($this->key($limit), $limit->decaySeconds);
            }
        }
    }

    protected function key(Limit $limit): string
    {
        return $this->cacheKey('converse-send', null, $limit->key);
    }

    protected function tooManyTurns(WebChatRequest $request, Limit $limit): Response
    {
        $seconds = max(1, $this->limiter->availableIn($this->key($limit)));

        $headers = [
            'X-RateLimit-Limit' => $limit->maxAttempts,
            'X-RateLimit-Remaining' => 0,
            'Retry-After' => $seconds,
            'X-RateLimit-Reset' => $this->availableAt($seconds),
            'Cache-Control' => 'no-store',
        ];

        /** @var (callable(WebChatRequest, array<string, mixed>): Response)|null $respond */
        $respond = $limit->responseCallback;

        if ($respond !== null) {
            return $respond($request, $headers);
        }

        return new JsonResponse([
            'message' => "Too many messages. Try again in {$seconds} ".Str::plural('second', $seconds).'.',
            'code' => 'rate_limited',
            'retryAfter' => $seconds,
        ], 429, $headers);
    }
}
