<?php

declare(strict_types=1);

use Laravel\Converse\Drivers\Web\WebChatOptions;
use Laravel\Converse\Exceptions\ConverseException;

it('refuses an unknown execution mode while reading the config', function (): void {
    expect(fn (): WebChatOptions => WebChatOptions::fromConfig(['execution' => 'queue']))
        ->toThrow(ConverseException::class, 'Web execution [queue] is not one of [auto], [after_response] or [queued].');
});

it('runs turns after the response unless told to queue them', function (string $execution, bool $afterResponse): void {
    expect(WebChatOptions::fromConfig(['execution' => $execution])->runsTurnsAfterResponse())->toBe($afterResponse);
})->with([
    'after_response' => ['after_response', true],
    'queued' => ['queued', false],
    'auto' => ['auto', true],
]);

it('reads the heartbeat interval from the config', function (array $config, int $milliseconds): void {
    expect(WebChatOptions::fromConfig($config)->heartbeatMilliseconds())->toBe($milliseconds);
})->with([
    'every two seconds by default' => [[], 2000],
    'configured' => [['heartbeat' => '3'], 3000],
    'disabled' => [['heartbeat' => 0], 0],
    'negative' => [['heartbeat' => -3], 0],
]);

it('never polls a live thread without pausing', function (array $config, int $milliseconds): void {
    expect(WebChatOptions::fromConfig($config)->pollMilliseconds())->toBe($milliseconds);
})->with([
    'every 100 milliseconds by default' => [[], 100],
    'configured' => [['poll_milliseconds' => '250'], 250],
    'zero' => [['poll_milliseconds' => 0], 1],
    'negative' => [['poll_milliseconds' => -5], 1],
]);
