<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Concerns;

use Illuminate\Support\Str;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Converse\AgentBot;
use Laravel\Converse\Ai\AgentParticipant;
use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\Approval;
use Laravel\Converse\ApprovalTool;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Thread;

trait HandlesApprovals
{
    public function resolveApprovalAction(AgentBot $bot, Action $action, Thread $thread): void
    {
        $this->decide($bot, $thread, $action->user(), (string) $action->value(), $action->actionId() === Approval::APPROVE_ACTION);
    }

    public function resolveApprovalReply(AgentBot $bot, Message $message, Thread $thread): bool
    {
        $approved = Approval::decisionFromReply($message->text());

        if ($approved === null || $message->isScheduled()) {
            return false;
        }

        $token = $this->conversations->pendingApproval($thread);

        if ($token === null) {
            return false;
        }

        $this->decide($bot, $thread, $message->user(), $token, $approved);

        return true;
    }

    public function isApprovalAction(Action $action): bool
    {
        return in_array($action->actionId(), [Approval::APPROVE_ACTION, Approval::REJECT_ACTION], true);
    }

    protected function acknowledgeRejection(Thread $thread, ?StreamedAgentResponse $completed): void
    {
        if ($completed instanceof StreamedAgentResponse && $completed->pendingApprovals->isNotEmpty()) {
            return;
        }

        $thread->send(static::REJECTED);
    }

    protected function requestApproval(AgentBot $bot, Message $message, Thread $thread, ?StreamedAgentResponse $response): void
    {
        if (! $response instanceof StreamedAgentResponse || $response->pendingApprovals->isEmpty()) {
            return;
        }

        if ($response->conversationId === null) {
            $thread->send('Tool approval requires durable Laravel AI memory.');

            return;
        }

        $token = Str::random(40);

        $approval = new Approval(
            $token,
            $response->pendingApprovals->map(fn (PendingApproval $pending): ApprovalTool => new ApprovalTool(
                $pending->id,
                $pending->tool,
                $pending->arguments,
                $pending->reason,
            )),
        );

        $card = $thread->requestApproval($approval);

        $this->conversations->putApproval($thread, $token, new ApprovalContinuation(
            $message->isScheduled() ? null : $message->user()->id(),
            $message,
            $response->conversationId,
            $approval,
            $card,
            $response->conversationUser instanceof AgentParticipant ? $response->conversationUser : null,
        ), $this->approvalSeconds());
    }

    protected function approvalSeconds(): int
    {
        return max(1, (int) config('converse.processing.approval_ttl'));
    }
}
