<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Illuminate\Http\Request;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;

class WebDriver extends Driver
{
    public function verify(Request $request): bool
    {
        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message>
     */
    public function events(array $payload): iterable
    {
        return [];
    }

    public function createMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        throw new DriverException("Connection [{$this->connection()}] only answers inside a browser turn.");
    }
}
