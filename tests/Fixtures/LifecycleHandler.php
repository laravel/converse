<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Closure;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\HandlesFallback;
use Laravel\Converse\Contracts\HandlesMessageDeletions;
use Laravel\Converse\Contracts\HandlesMessageUpdates;

class LifecycleHandler implements HandlesFallback, HandlesMessageDeletions, HandlesMessageUpdates
{
    public static ?Closure $callback = null;

    public function handleFallback(BotEvent $event): void
    {
        if (static::$callback instanceof Closure) {
            (static::$callback)('fallback', $event);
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
