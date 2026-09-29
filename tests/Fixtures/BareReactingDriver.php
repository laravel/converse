<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Illuminate\Http\Request;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;

class BareReactingDriver extends Driver
{
    public function verify(Request $request): bool
    {
        return true;
    }

    /** @return iterable<int, never> */
    public function events(array $payload): iterable
    {
        return [];
    }

    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        return new SentMessage($thread, 'sent-1');
    }
}
