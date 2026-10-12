<?php

declare(strict_types=1);

use Laravel\Converse\Drivers\Web\WebChatOptions;
use Laravel\Converse\Enums\WebExecution;

it('queues turns unless told not to or the queue connection is sync', function (array $config, string $driver, WebExecution $execution): void {
    config()->set('queue.default', 'turns');
    config()->set('queue.connections.turns.driver', $driver);

    expect(WebChatOptions::fromConfig($config)->execution())->toBe($execution);
})->with([
    'queued by default' => [[], 'redis', WebExecution::Queued],
    'not queued' => [['queue' => false], 'redis', WebExecution::AfterResponse],
    'sync connection' => [['queue' => true], 'sync', WebExecution::AfterResponse],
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
