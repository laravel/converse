<?php

declare(strict_types=1);

namespace Laravel\Converse\Exceptions;

class RunNotFoundException extends ConverseException
{
    public static function for(string $runId): static
    {
        return new static("Run [{$runId}] does not exist.");
    }
}
