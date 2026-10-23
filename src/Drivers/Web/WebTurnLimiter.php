<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Http\Requests\Web\WebChatRequest;
use Symfony\Component\HttpFoundation\Response;

/** @internal */
class WebTurnLimiter
{
    public const string LIMITER = 'converse-send';

    public function __construct(
        protected RateLimiter $limiter,
        protected RunStore $runs,
        protected ThreadCoordinator $coordinator,
    ) {}

    /**
     * @param  Closure(): bool  $claim
     */
    public function admit(WebChatRequest $request, Closure $claim): Response|bool
    {
        $concurrentTurns = $request->driver()->options()->concurrentTurns();

        if ($concurrentTurns < 1) {
            return $this->throttle($request, $claim);
        }

        return $this->coordinator->withChannelLock($request->thread(), fn (): Response|bool => $this->runs->liveRunCount($request->thread()) >= $concurrentTurns
            ? $this->tooManyConcurrentTurns()
            : $this->throttle($request, $claim));
    }

    /**
     * @param  Closure(): bool  $claim
     */
    protected function throttle(WebChatRequest $request, Closure $claim): Response|bool
    {
        $counted = [];

        foreach ($this->limits($request) as $limit) {
            $key = static::LIMITER.':'.$limit->key;
            $counted[] = $key;

            if ($this->limiter->increment($key, $limit->decaySeconds) > $limit->maxAttempts) {
                $this->refund($counted);

                return $this->tooManyTurns($request, $limit, $key);
            }
        }

        $claimed = $claim();

        if (! $claimed) {
            $this->refund($counted);
        }

        return $claimed;
    }

    /**
     * @return list<Limit>
     */
    protected function limits(WebChatRequest $request): array
    {
        $limiter = $this->limiter->limiter(static::LIMITER);

        if ($limiter === null) {
            return [];
        }

        return array_values(Collection::wrap($limiter($request))
            ->filter(fn (mixed $limit): bool => $limit instanceof Limit && ! $limit instanceof Unlimited)
            ->all());
    }

    /**
     * @param  list<string>  $keys
     */
    protected function refund(array $keys): void
    {
        foreach ($keys as $key) {
            $this->limiter->decrement($key);
        }
    }

    protected function tooManyTurns(WebChatRequest $request, Limit $limit, string $key): Response
    {
        $seconds = max(1, $this->limiter->availableIn($key));
        $headers = ['Retry-After' => $seconds, 'Cache-Control' => 'no-store'];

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

    protected function tooManyConcurrentTurns(): JsonResponse
    {
        return new JsonResponse([
            'message' => 'Too many answers are running at once. Try again once one has finished.',
            'code' => 'concurrent_turn_limit',
        ], 429, ['Cache-Control' => 'no-store']);
    }
}
