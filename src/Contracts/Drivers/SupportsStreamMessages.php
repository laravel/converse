<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\Thread;

interface SupportsStreamMessages extends Driver
{
    public function streamMessage(Thread $thread, string $delta): void;
}
