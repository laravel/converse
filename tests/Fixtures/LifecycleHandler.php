<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Closure;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\HandlesEvents;
use Laravel\Converse\Contracts\HandlesMessageDeletions;
use Laravel\Converse\Contracts\HandlesMessageUpdates;

class LifecycleHandler implements HandlesEvents, HandlesMessageDeletions, HandlesMessageUpdates
{
    public static ?Closure $callback = null;

    public function handle(BotEvent $event): void
    {
        if (static::$callback instanceof Closure) {
            (static::$callback)('event', $event);
        }
    }

    public function handleMessageUpdate(MessageUpdated $event): void
    {
        if (static::$callback instanceof Closure) {
            (static::$callback)('updated', $event);
        }
    }

    public function handleMessageDeletion(MessageDeleted $event): void
    {
        if (static::$callback instanceof Closure) {
            (static::$callback)('deleted', $event);
        }
    }
}
