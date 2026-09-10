<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\Contracts\Drivers\SupportsStreamMessages;
use Laravel\Converse\Thread;

class StreamMessageAction extends Action
{
    public function handle(Thread $thread, string $delta): void
    {
        rescue(function () use ($thread, $delta): void {
            $this->optionalDriverFor($thread, SupportsStreamMessages::class)
                ?->streamMessage($thread, $delta);
        });
    }
}
