<?php

declare(strict_types=1);

namespace Laravel\Converse\BotEvents;

use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

class MessageUpdated implements BotEvent
{
    public function __construct(protected Message $message) {}

    public function message(): Message
    {
        return $this->message;
    }

    public function thread(): Thread
    {
        return $this->message->thread();
    }

    public function withThread(Thread $thread): static
    {
        return $this->withMessage($this->message->withThread($thread));
    }

    public function withMessage(Message $message): static
    {
        $event = clone $this;
        $event->message = $message;

        return $event;
    }

    public function user(): User
    {
        return $this->message->user();
    }

    public function isDirectMessage(): bool
    {
        return $this->message->isDirectMessage();
    }

    public function eventId(): ?string
    {
        return $this->message->eventId();
    }
}
