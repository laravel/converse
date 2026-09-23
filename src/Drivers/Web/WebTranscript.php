<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Laravel\Ai\AgentUserInteraction\AgentUserInteraction;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Contracts\ConversationStore as AiConversationStore;
use Laravel\Ai\Contracts\PaginatesConversations;
use Laravel\Ai\Contracts\ResolvesPendingApprovals;
use Laravel\Ai\Messages\Message as AiMessage;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Storage\StoredMessage;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Thread;

class WebTranscript
{
    protected const int MAX_MESSAGES = 50;

    public function __construct(
        protected BotRegistrar $registrar,
        protected ConversationStore $conversations,
        protected AiConversationStore $agentConversations,
    ) {}

    /**
     * @return array{messages: list<array<string, mixed>>, interrupts: list<array<string, mixed>>}
     */
    public function state(Thread $thread): array
    {
        if (! $this->isAgentThread($thread)) {
            return ['messages' => $this->handlerMessages($thread), 'interrupts' => []];
        }

        return AgentUserInteraction::toClientState($this->agentMessages($this->agentConversation($thread)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function snapshot(Thread $thread, string $runId): array
    {
        $state = $this->state($thread);

        return [
            ['type' => 'RUN_STARTED', 'threadId' => $thread->id(), 'runId' => $runId],
            ['type' => 'MESSAGES_SNAPSHOT', 'messages' => $state['messages']],
            ['type' => 'RUN_FINISHED', 'threadId' => $thread->id(), 'runId' => $runId, ...$this->outcome($state['interrupts'])],
        ];
    }

    public function newestUserMessageId(Thread $thread): ?string
    {
        if (! $this->isAgentThread($thread)) {
            return $this->newestHandlerUserMessageId($thread);
        }

        return $this->newestAgentUserMessageId($this->agentConversation($thread));
    }

    /**
     * @return list<string>|null
     */
    public function pendingApprovalIds(Thread $thread): ?array
    {
        if (! $this->agentConversations instanceof ResolvesPendingApprovals) {
            return null;
        }

        $agentConversation = $this->agentConversation($thread);

        if ($agentConversation === null) {
            return [];
        }

        return array_map(
            fn (PendingApproval $approval): string => $approval->id,
            $this->agentConversations->pendingApprovalsFor($agentConversation),
        );
    }

    protected function newestHandlerUserMessageId(Thread $thread): ?string
    {
        $newest = $this->conversations->messages($thread, $thread->bot(), 1)->first();

        if (! $newest instanceof Message || $newest->user()->isSelf()) {
            return null;
        }

        return $newest->id();
    }

    protected function newestAgentUserMessageId(?string $agentConversation): ?string
    {
        if ($agentConversation === null || ! $this->agentConversations instanceof PaginatesConversations) {
            return null;
        }

        $newest = collect($this->agentConversations->paginateConversationMessages($agentConversation, 1)->items())->first();

        if (! $newest instanceof StoredMessage || $newest->role !== 'user') {
            return null;
        }

        return $newest->id;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function handlerMessages(Thread $thread): array
    {
        return array_values($this->conversations->messages($thread, $thread->bot(), static::MAX_MESSAGES)
            ->reverse()
            ->map(fn (Message $message): array => [
                'id' => $message->id() ?? (string) $message->storageId(),
                'role' => $message->user()->isSelf() ? 'assistant' : 'user',
                'content' => $message->text(),
            ])
            ->all());
    }

    /**
     * @return iterable<int, AiMessage|ConversationMessage>
     */
    protected function agentMessages(?string $agentConversation): iterable
    {
        if ($agentConversation === null) {
            return [];
        }

        if (! $this->agentConversations instanceof PaginatesConversations) {
            return $this->agentConversations->getLatestConversationMessages($agentConversation, static::MAX_MESSAGES);
        }

        return collect($this->agentConversations->paginateConversationMessages($agentConversation, static::MAX_MESSAGES)->items())
            ->reverse()
            ->map(fn (StoredMessage $message): ConversationMessage => (new ConversationMessage)->forceFill($message->toArray()))
            ->values();
    }

    protected function agentConversation(Thread $thread): ?string
    {
        return $this->conversations->agentConversation((string) $thread->bot(), $thread);
    }

    protected function isAgentThread(Thread $thread): bool
    {
        return $this->registrar->registered((string) $thread->bot())->isAgentBot();
    }

    /**
     * @param  list<array<string, mixed>>  $interrupts
     * @return array<string, mixed>
     */
    protected function outcome(array $interrupts): array
    {
        return $interrupts === [] ? [] : ['outcome' => ['type' => 'interrupt', 'interrupts' => $interrupts]];
    }
}
