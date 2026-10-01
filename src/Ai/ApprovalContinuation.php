<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Illuminate\Support\Collection;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\SentMessage;

class ApprovalContinuation
{
    /**
     * @param  Collection<int, string>  $approvalIds
     */
    public function __construct(
        protected ?string $user,
        protected Message $message,
        protected string $conversationId,
        protected Collection $approvalIds,
        protected SentMessage $card,
        protected ?AgentParticipant $participant = null,
    ) {}

    public function user(): ?string
    {
        return $this->user;
    }

    public function message(): Message
    {
        return $this->message;
    }

    public function conversationId(): string
    {
        return $this->conversationId;
    }

    /**
     * @return Collection<int, string>
     */
    public function approvalIds(): Collection
    {
        return $this->approvalIds;
    }

    public function card(): SentMessage
    {
        return $this->card;
    }

    public function participant(): ?AgentParticipant
    {
        return $this->participant;
    }
}
