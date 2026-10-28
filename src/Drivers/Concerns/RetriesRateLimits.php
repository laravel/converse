<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Concerns;

use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Exceptions\RateLimitedException;
use Throwable;

trait RetriesRateLimits
{
    protected const int RATE_LIMIT_FALLBACK = 60;

    abstract protected function rateLimitDelay(Response $response): ?int;

    protected function rateLimitWait(int $attempt, Throwable $exception): int
    {
        return ($this->inlineRateLimitDelay($exception) ?? 0) * 1000;
    }

    protected function waitsOutRateLimit(Throwable $exception): bool
    {
        return $this->inlineRateLimitDelay($exception) !== null;
    }

    protected function inlineRateLimitDelay(Throwable $exception): ?int
    {
        $delay = match (true) {
            $exception instanceof RequestException => $this->rateLimitDelay($exception->response),
            $exception instanceof RateLimitedException => $exception->retryAfter(),
            default => null,
        };

        return $delay !== null && $delay <= (int) config('converse.processing.rate_limit_wait', 5) ? $delay : null;
    }

    protected function requestFailed(string $message, Response $response): DriverRequestException
    {
        $delay = $this->rateLimitDelay($response);

        return $delay === null
            ? new DriverRequestException($message, $response)
            : new RateLimitedException($message, $response, $delay);
    }

    protected static function retryAfterHeader(Response $response): ?int
    {
        $seconds = $response->header('Retry-After');

        return is_numeric($seconds) ? max(0, (int) $seconds) : null;
    }
}
