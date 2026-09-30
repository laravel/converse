<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Laravel\Converse\Bot;
use Laravel\Converse\Thread;

interface RecordsInTranscript extends BotEvent
{
    public function record(ConversationStore $conversations, Bot $bot, Thread $thread): void;
}
