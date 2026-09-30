<?php

declare(strict_types=1);

namespace Laravel\Converse\BotEvents;

use Laravel\Converse\Bot;
use Laravel\Converse\BotEvents\Concerns\InteractsWithEvent;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\RecordsInTranscript;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

class Command implements RecordsInTranscript
{
    use InteractsWithEvent;

    /** @param  array<string, mixed>  $raw */
    public function __construct(
        protected Thread $thread,
        protected string $command,
        protected User $user,
        protected string $text = '',
        protected ?string $eventId = null,
        protected array $raw = [],
        protected bool $isDirectMessage = false,
    ) {}

    /** @internal */
    public function record(ConversationStore $conversations, Bot $bot, Thread $thread): void
    {
        $conversations->storeCommand($this);
    }

    public function command(): string
    {
        return $this->command;
    }

    public function text(): string
    {
        return $this->text;
    }
}
