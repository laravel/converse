<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools\Concerns;

use Closure;
use Laravel\Converse\Exceptions\UnsupportedCapabilityException;

trait RescuesUnsupportedCapabilities
{
    /**
     * @param  Closure(): string  $callback
     */
    protected function rescueUnsupported(Closure $callback): string
    {
        try {
            return $callback();
        } catch (UnsupportedCapabilityException $unsupportedCapabilityException) {
            return $unsupportedCapabilityException->getMessage();
        }
    }
}
