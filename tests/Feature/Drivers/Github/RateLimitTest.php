<?php

declare(strict_types=1);

use Carbon\CarbonInterval;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Exceptions\RateLimitedException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Pest\Expectation;

beforeEach(function (): void {
    Sleep::fake();

    config()->set('converse.connections.github.app_id', '12345');
    config()->set('converse.connections.github.private_key', githubPrivateKey());

    $this->driver = Converse::connection('github');
});

it('waits out a short secondary rate limit and comments again', function (): void {
    githubFake(['api.github.com/repos/*/issues/*/comments' => Http::sequence()
        ->push(['message' => 'You have exceeded a secondary rate limit.'], 403, ['retry-after' => '3'])
        ->push(['id' => 5002], 201),
    ]);

    $sent = $this->driver->sendMessage(new Thread('github', 'laravel/converse', '42'), 'Shipped.');

    expect($sent->id())->toBe('comment:5002')
        ->and(githubRequests())->toHaveCount(2);

    Sleep::assertSlept(fn (CarbonInterval $duration): bool => $duration->totalSeconds === 3.0);
});

it('waits for the rate limit to reset', function (): void {
    $this->freezeTime();

    githubFake(['api.github.com/repos/*/issues/*/comments' => Http::response(['message' => 'API rate limit exceeded.'], 403, [
        'x-ratelimit-remaining' => '0',
        'x-ratelimit-reset' => (string) (now()->getTimestamp() + 120),
    ])]);

    expect(fn () => $this->driver->sendMessage(new Thread('github', 'laravel/converse', '42'), 'Shipped.'))
        ->toThrow(fn (RateLimitedException $exception): Expectation => expect($exception->retryAfter())->toBe(120));
});

it('waits a minute for a secondary rate limit without a retry header', function (): void {
    githubFake(['api.github.com/repos/*/issues/*/comments' => Http::response(['message' => 'You have exceeded a secondary rate limit.'], 403)]);

    expect(fn () => $this->driver->sendMessage(new Thread('github', 'laravel/converse', '42'), 'Shipped.'))
        ->toThrow(fn (RateLimitedException $exception): Expectation => expect($exception->retryAfter())->toBe(60))
        ->and(githubRequests())->toHaveCount(1);
});

it('does not ask for a new installation token when the token request is rate limited', function (): void {
    githubFake(['*/app/installations/*/access_tokens' => Http::response(['message' => 'API rate limit exceeded.'], 429, ['retry-after' => '30'])]);

    expect(fn () => $this->driver->sendMessage(new Thread('github', 'laravel/converse', '42'), 'Shipped.'))
        ->toThrow(fn (RateLimitedException $exception): Expectation => expect($exception->retryAfter())->toBe(30));

    Http::assertSentCount(2);
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/access_tokens'));
});

it('does not mistake a forbidden request for a rate limit', function (): void {
    githubFake(['api.github.com/repos/*/issues/*/comments' => Http::response(['message' => 'Resource not accessible by integration'], 403)]);

    expect(fn () => $this->driver->sendMessage(new Thread('github', 'laravel/converse', '42'), 'Shipped.'))
        ->toThrow(fn (DriverRequestException $exception): Expectation => expect($exception)->not->toBeInstanceOf(RateLimitedException::class));
});
