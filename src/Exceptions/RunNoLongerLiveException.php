<?php

declare(strict_types=1);

namespace Laravel\Converse\Exceptions;

class RunNoLongerLiveException extends ConverseException
{
    public static function settled(string $runId): static
    {
        return new static("Run [{$runId}] has settled and takes no more events.");
    }

    public static function claimLost(string $runId): static
    {
        return new static("Run [{$runId}] no longer holds its thread and takes no more events.");
    }
}
