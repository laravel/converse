<?php

declare(strict_types=1);

namespace Laravel\Converse\Enums;

enum WebExecution: string
{
    case Queued = 'queued';

    case AfterResponse = 'after_response';

    public static function fromQueue(): self
    {
        $connection = config('converse.queue.connection') ?? config('queue.default');

        return config("queue.connections.{$connection}.driver") !== 'sync'
            ? self::Queued
            : self::AfterResponse;
    }
}
