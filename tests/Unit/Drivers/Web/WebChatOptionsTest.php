<?php

declare(strict_types=1);

use Laravel\Converse\Drivers\Web\WebChatOptions;
use Laravel\Converse\Enums\WebExecution;
use Laravel\Converse\Enums\WebTransport;
use Laravel\Converse\Exceptions\ConverseException;

it('queues turns unless the queue connection is sync', function (string $driver, WebExecution $execution): void {
    config()->set('queue.default', 'turns');
    config()->set('queue.connections.turns.driver', $driver);

    expect(WebChatOptions::fromConfig([])->execution())->toBe($execution);
})->with([
    'queued connection' => ['redis', WebExecution::Queued],
    'sync connection' => ['sync', WebExecution::AfterResponse],
]);

it('runs turns for the processing timeout unless the connection sets its own', function (array $config, int $seconds): void {
    config()->set('converse.processing.timeout', 90);

    expect(WebChatOptions::fromConfig($config)->runTimeoutSeconds())->toBe($seconds);
})->with([
    'processing timeout' => [[], 90],
    'connection timeout' => [['run_timeout' => '120'], 120],
]);

it('reads the heartbeat interval from the config', function (array $config, int $milliseconds): void {
    expect(WebChatOptions::fromConfig($config)->streamHeartbeatMilliseconds())->toBe($milliseconds);
})->with([
    'every two seconds by default' => [[], 2000],
    'configured' => [['stream_heartbeat' => '3'], 3000],
    'disabled' => [['stream_heartbeat' => 0], 0],
    'negative' => [['stream_heartbeat' => -3], 0],
]);

it('reads how many turns may run at once', function (array $config, int $turns): void {
    expect(WebChatOptions::fromConfig($config)->concurrentTurns())->toBe($turns);
})->with([
    'three by default' => [[], 3],
    'configured' => [['concurrent_turns' => '5'], 5],
    'unlimited' => [['concurrent_turns' => 0], 0],
    'negative' => [['concurrent_turns' => -2], 0],
]);

it('never reads a followed thread again without pausing', function (array $config, int $milliseconds): void {
    expect(WebChatOptions::fromConfig($config)->streamIntervalMilliseconds())->toBe($milliseconds);
})->with([
    'every 100 milliseconds by default' => [[], 100],
    'configured' => [['stream_interval' => '0.25'], 250],
    'zero' => [['stream_interval' => 0], 1],
    'negative' => [['stream_interval' => -5], 1],
]);

it('allows guests only when the option is truthy', function (array $config, bool $allowed): void {
    expect(WebChatOptions::fromConfig($config)->allowsGuests())->toBe($allowed);
})->with([
    'refused by default' => [[], false],
    'allowed' => [['guests' => true], true],
    'refused' => [['guests' => false], false],
    'allowed by a string' => [['guests' => 'true'], true],
    'allowed by a number' => [['guests' => 1], true],
    'allowed by a numeric string' => [['guests' => '1'], true],
    'refused by a numeric string' => [['guests' => '0'], false],
    'refused by an unknown string' => [['guests' => 'maybe'], false],
]);

it('reads the guard users are resolved from', function (array $config, ?string $guard): void {
    expect(WebChatOptions::fromConfig($config)->guard())->toBe($guard);
})->with([
    'the default guard by default' => [[], null],
    'configured' => [['guard' => 'admin'], 'admin'],
    'unset' => [['guard' => null], null],
]);

it('streams unless told to poll', function (array $config, WebTransport $transport): void {
    expect(WebChatOptions::fromConfig($config)->transport())->toBe($transport);
})->with([
    'streams by default' => [[], WebTransport::Stream],
    'streams' => [['transport' => 'stream'], WebTransport::Stream],
    'polls' => [['transport' => 'poll'], WebTransport::Poll],
]);

it('asks a polling browser to wait the configured seconds, never less than a millisecond', function (array $config, int $milliseconds): void {
    expect(WebChatOptions::fromConfig($config)->pollIntervalMilliseconds())->toBe($milliseconds);
})->with([
    'default' => [[], 2000],
    'configured' => [['poll_interval' => '5'], 5000],
    'fraction' => [['poll_interval' => 0.25], 250],
    'zero' => [['poll_interval' => 0], 1],
    'negative' => [['poll_interval' => -1], 1],
]);

it('derives a transport and its interval, leaving the options it came from untouched', function (): void {
    $options = WebChatOptions::fromConfig([]);

    $polling = $options->withTransport(WebTransport::Poll, 5);
    $streaming = $options->withTransport(WebTransport::Stream, 0.25);

    expect($polling->transport())->toBe(WebTransport::Poll)
        ->and($polling->pollIntervalMilliseconds())->toBe(5000)
        ->and($polling->streamIntervalMilliseconds())->toBe(100)
        ->and($streaming->transport())->toBe(WebTransport::Stream)
        ->and($streaming->streamIntervalMilliseconds())->toBe(250)
        ->and($streaming->pollIntervalMilliseconds())->toBe(2000)
        ->and($options->withTransport(WebTransport::Poll)->pollIntervalMilliseconds())->toBe(2000)
        ->and($options->transport())->toBe(WebTransport::Stream);
});

it('refuses a transport it does not know', function (): void {
    WebChatOptions::fromConfig(['name' => 'web_polled', 'transport' => 'websocket']);
})->throws(ConverseException::class, 'Web connection [web_polled] has an unsupported transport [websocket]. Use [stream] or [poll].');
