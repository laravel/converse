<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\Thread;

interface SupportsStreamMessages extends Driver
{
    /**
     * @param  array<string, mixed>  $event
     */
    public function stream(Thread $thread, array $event): void;
}
