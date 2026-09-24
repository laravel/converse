<?php

declare(strict_types=1);

namespace Laravel\Converse\Exceptions;

use Laravel\Converse\Enums\Capability;

class UnsupportedCapabilityException extends ConverseException
{
    public static function for(string $connection, Capability ...$capabilities): static
    {
        return new static(sprintf(
            'The [%s] connection does not support %s.',
            $connection,
            collect($capabilities)->map->label()->implode(' or '),
        ));
    }
}
