<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Laravel\Converse\Approval;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;

class ApprovalContinuation
{
    public function __construct(
        protected string $bot,
        protected string $threadId,
        protected ?string $user,
        protected Message $message,
        protected string $conversationId,
        protected Approval $approval,
        protected SentMessage $card,
        protected ?AgentParticipant $participant = null,
    ) {}

    public function bot(): string
    {
        return $this->bot;
    }

    public function threadId(): string
    {
        return $this->threadId;
    }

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

    public function approval(): Approval
    {
        return $this->approval;
    }

    public function belongsTo(Thread $thread, string $user): bool
    {
        return $this->bot === $thread->bot()
            && $this->threadId === $thread->encode()
            && ($this->user === null || $this->user === $user);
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
