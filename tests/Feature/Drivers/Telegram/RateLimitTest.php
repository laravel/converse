<?php

declare(strict_types=1);

use Carbon\CarbonInterval;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Converse\Exceptions\RateLimitedException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;

beforeEach(function (): void {
    Sleep::fake();

    config()->set('converse.connections.telegram.bot_token', 'test-token');

    $this->driver = Converse::connection('telegram');
});

function telegramFloodLimit(int $retryAfter): array
{
    return [
        'ok' => false,
        'error_code' => 429,
        'description' => "Too Many Requests: retry after {$retryAfter}",
        'parameters' => ['retry_after' => $retryAfter],
    ];
}

it('waits out a short flood limit and sends again', function (): void {
    Http::fake(['api.telegram.org/*' => Http::sequence()
        ->push(telegramFloodLimit(2), 429)
        ->push(['ok' => true, 'result' => ['message_id' => 7]]),
    ]);

    $sent = $this->driver->sendMessage(new Thread('telegram', '12345'), 'Hello');

    expect($sent->id())->toBe('7');

    Http::assertSentCount(2);
    Sleep::assertSlept(fn (CarbonInterval $duration): bool => $duration->totalSeconds === 2.0);
});

it('throws the wait of a flood limit too long to wait out', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(telegramFloodLimit(30), 429)]);

    try {
        $this->driver->sendMessage(new Thread('telegram', '12345'), 'Hello');

        $this->fail('The flood limit was not thrown.');
    } catch (RateLimitedException $rateLimitedException) {
        expect($rateLimitedException->retryAfter())->toBe(30)
            ->and($rateLimitedException->getMessage())->toBe('Telegram API call [sendMessage] failed with status [429] and error [Too Many Requests: retry after 30].');
    }

    Http::assertSentCount(1);
    Sleep::assertNeverSlept();
});
