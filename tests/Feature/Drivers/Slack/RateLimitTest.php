<?php

declare(strict_types=1);

use Carbon\CarbonInterval;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Converse\Exceptions\RateLimitedException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Pest\Expectation;

beforeEach(function (): void {
    Sleep::fake();

    config()->set('converse.connections.slack.bot_token', 'xoxb-test');

    $this->driver = Converse::connection('slack');
});

it('waits out a short rate limit and sends again', function (): void {
    Http::fake(['slack.com/*' => Http::sequence()
        ->push(['ok' => false, 'error' => 'ratelimited'], 429, ['Retry-After' => '1'])
        ->push(['ok' => true, 'ts' => '1700.1']),
    ]);

    $sent = $this->driver->sendMessage(new Thread('slack', 'C123'), 'Hello');

    expect($sent->id())->toBe('1700.1');

    Http::assertSentCount(2);
    Sleep::assertSlept(fn (CarbonInterval $duration): bool => $duration->totalSeconds === 1.0);
});

it('throws the Retry-After of a rate limit too long to wait out', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => false, 'error' => 'ratelimited'], 429, ['Retry-After' => '30'])]);

    expect(fn () => $this->driver->sendMessage(new Thread('slack', 'C123'), 'Hello'))
        ->toThrow(fn (RateLimitedException $exception): Expectation => expect($exception->retryAfter())->toBe(30)
            ->and($exception->getMessage())->toBe('Slack API call [chat.postMessage] failed with status [429] and error [ratelimited].'));

    Http::assertSentCount(1);
});

it('treats a posting limit as a rate limit', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => false, 'error' => 'rate_limited'])]);

    expect(fn () => $this->driver->sendMessage(new Thread('slack', 'C123'), 'Hello'))
        ->toThrow(fn (RateLimitedException $exception): Expectation => expect($exception->retryAfter())->toBe(60));
});

it('waits out a short posting limit and sends again', function (): void {
    Http::fake(['slack.com/*' => Http::sequence()
        ->push(['ok' => false, 'error' => 'rate_limited'], 200, ['Retry-After' => '2'])
        ->push(['ok' => true, 'ts' => '1700.1']),
    ]);

    $sent = $this->driver->sendMessage(new Thread('slack', 'C123'), 'Hello');

    expect($sent->id())->toBe('1700.1');

    Http::assertSentCount(2);
    Sleep::assertSlept(fn (CarbonInterval $duration): bool => $duration->totalSeconds === 2.0);
});

it('throws a posting limit that is still in place after waiting it out', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => false, 'error' => 'rate_limited'], 200, ['Retry-After' => '2'])]);

    expect(fn () => $this->driver->sendMessage(new Thread('slack', 'C123'), 'Hello'))
        ->toThrow(fn (RateLimitedException $exception): Expectation => expect($exception->retryAfter())->toBe(2));

    Http::assertSentCount(2);
});

it('sends a request at most three times when rate limits of both shapes follow each other', function (): void {
    Http::fake(['slack.com/*' => Http::sequence()
        ->push(['ok' => false, 'error' => 'ratelimited'], 429, ['Retry-After' => '1'])
        ->push(['ok' => false, 'error' => 'rate_limited'], 200, ['Retry-After' => '1'])
        ->push(['ok' => false, 'error' => 'ratelimited'], 429, ['Retry-After' => '1'])
        ->push(['ok' => true, 'ts' => '1700.1']),
    ]);

    expect(fn () => $this->driver->sendMessage(new Thread('slack', 'C123'), 'Hello'))
        ->toThrow(fn (RateLimitedException $exception): Expectation => expect($exception->retryAfter())->toBe(1));

    Http::assertSentCount(3);
});

it('throws every rate limit when waiting inline is turned off', function (): void {
    config()->set('converse.processing.rate_limit_wait', 0);

    Http::fake(['slack.com/*' => Http::response(['ok' => false, 'error' => 'ratelimited'], 429, ['Retry-After' => '1'])]);

    expect(fn () => $this->driver->sendMessage(new Thread('slack', 'C123'), 'Hello'))
        ->toThrow(RateLimitedException::class);

    Http::assertSentCount(1);
    Sleep::assertNeverSlept();
});
