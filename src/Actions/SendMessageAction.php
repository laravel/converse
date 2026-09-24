<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

class SendMessageAction extends Action
{
    public function __construct(
        protected ConversationStore $conversations,
        protected ThreadContext $context,
    ) {}

    public function handle(Thread $thread, Card|Markdown|string $content, ?Thread $to = null): SentMessage
    {
        $driver = $thread->driver();
        $target = $to ?? $thread;

        $sent = $this->context->for($thread, fn (): SentMessage => $driver->sendMessage($target, $content));

        $this->conversations->storeBotMessage($thread->bot(), $sent, $this->textFor($content));

        return $sent;
    }
}
