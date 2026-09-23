<?php

declare(strict_types=1);

namespace Laravel\Converse\Exceptions;

class RunNotFoundException extends ConverseException
{
    public static function forRun(string $runId): static
    {
        return new static("Run [{$runId}] does not exist.");
    }
}
