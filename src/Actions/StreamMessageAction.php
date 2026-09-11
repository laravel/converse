<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\Contracts\Drivers\SupportsStreamMessages;
use Laravel\Converse\Thread;

class StreamMessageAction extends Action
{
    /**
     * @param  array<string, mixed>  $event
     */
    public function handle(Thread $thread, array $event): void
    {
        rescue(function () use ($thread, $event): void {
            $this->optionalDriverFor($thread, SupportsStreamMessages::class)?->stream($thread, $event);
        });
    }
}
