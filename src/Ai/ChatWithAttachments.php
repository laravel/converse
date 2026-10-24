<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Illuminate\Support\Collection;
use Laravel\Ai\AgentUserInteraction\Chat;
use Laravel\Ai\Files\File;
use Laravel\Ai\Messages\UserMessage;

class ChatWithAttachments extends Chat
{
    /**
     * @param  array<string, mixed>  $input
     * @param  Collection<int, File>  $attachments
     */
    public function __construct(array $input, protected Collection $attachments)
    {
        parent::__construct($input);
    }

    /**
     * @param  Collection<int, File>  $attachments
     */
    public static function from(Chat $chat, Collection $attachments): static
    {
        return new static($chat->input, $attachments);
    }

    public function message(): ?UserMessage
    {
        $message = parent::message();

        if (! $message instanceof UserMessage) {
            return null;
        }

        return new UserMessage($message->content ?? '', $message->attachments->concat($this->attachments));
    }
}
