<?php

declare(strict_types=1);

use Laravel\Converse\Drivers\Web\WebChatOptions;
use Laravel\Converse\Exceptions\ConverseException;

it('refuses an unknown execution mode while reading the config', function (): void {
    expect(fn (): WebChatOptions => WebChatOptions::fromConfig(['execution' => 'queue']))
        ->toThrow(ConverseException::class, 'Web execution [queue] is not one of [auto], [sync] or [queued].');
});

it('runs turns after the response unless told to queue them', function (string $execution, bool $afterResponse): void {
    expect(WebChatOptions::fromConfig(['execution' => $execution])->runsTurnsAfterResponse())->toBe($afterResponse);
})->with([
    'sync' => ['sync', true],
    'queued' => ['queued', false],
    'auto' => ['auto', true],
]);
