<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Laravel\Ai\AgentUserInteraction\AgentUserInteraction;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Contracts\ConversationStore as AiConversationStore;
use Laravel\Ai\Contracts\PaginatesConversations;
use Laravel\Ai\Contracts\ResolvesPendingApprovals;
use Laravel\Ai\Messages\Message as AiMessage;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Storage\StoredMessage;
use Laravel\Converse\AgentBot;
use Laravel\Converse\Ai\AgentResolver;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Runs\TurnEvents;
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
     * @internal
     *
     * @return array{messages: list<array<string, mixed>>, interrupts: list<array<string, mixed>>}
     */
    public function state(Thread $thread): array
    {
        if (! $this->isAgentThread($thread)) {
            return ['messages' => $this->handlerMessages($thread), 'interrupts' => []];
        }

        $agentConversation = $this->agentConversation($thread);

        if (! $this->agentConversations instanceof PaginatesConversations) {
            return AgentUserInteraction::toClientState($this->agentMessages($agentConversation));
        }

        $stored = $this->storedAgentMessages($agentConversation, static::MAX_MESSAGES);

        return [
            'messages' => $this->mergedClientMessages($thread, $stored),
            'interrupts' => AgentUserInteraction::toClientState($this->conversationMessages($stored))['interrupts'],
        ];
    }

    /**
     * @internal
     *
     * @return list<array<string, mixed>>
     */
    public function snapshot(Thread $thread, string $runId): array
    {
        $state = $this->state($thread);

        return [
            TurnEvents::runStarted($thread->id(), $runId),
            ['type' => 'MESSAGES_SNAPSHOT', 'messages' => $state['messages']],
            TurnEvents::runFinished($thread->id(), $runId, $state['interrupts']),
        ];
    }

    /** @internal */
    public function newestUserMessageId(Thread $thread): ?string
    {
        if (! $this->isAgentThread($thread)) {
            return $this->newestHandlerUserMessageId($thread);
        }

        $newest = $this->mergedMessages($thread, $this->newestStoredAgentMessages($thread), 1)->first();

        return match (true) {
            $newest instanceof StoredMessage => $newest->role === 'user' ? $newest->id : null,
            $newest instanceof Message => $newest->user()->isSelf() ? null : $newest->id(),
            default => null,
        };
    }

    /**
     * @internal
     *
     * @return list<string>|null
     */
    public function pendingApprovalIds(Thread $thread): ?array
    {
        $pending = $this->pendingApprovals($thread);

        if ($pending === null) {
            return null;
        }

        return array_map(fn (PendingApproval $approval): string => $approval->id, $pending);
    }

    /**
     * @internal
     *
     * @return list<PendingApproval>|null
     */
    public function pendingApprovals(Thread $thread): ?array
    {
        if (! $this->agentConversations instanceof ResolvesPendingApprovals) {
            return null;
        }

        $agentConversation = $this->agentConversation($thread);

        if ($agentConversation === null) {
            return [];
        }

        return $this->agentConversations->pendingApprovalsFor($agentConversation);
    }

    protected function newestHandlerUserMessageId(Thread $thread): ?string
    {
        $newest = $this->conversations->messages($thread, 1)->first();

        if (! $newest instanceof Message || $newest->user()->isSelf()) {
            return null;
        }

        return $newest->id();
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function handlerMessages(Thread $thread): array
    {
        return array_values($this->conversations->messages($thread, static::MAX_MESSAGES)
            ->reverse()
            ->map(fn (Message $message): array => $this->handlerMessage($message))
            ->all());
    }

    /**
     * @return array<string, mixed>
     */
    protected function handlerMessage(Message $message): array
    {
        return [
            'id' => $message->id() ?? (string) $message->storageId(),
            'role' => $message->user()->isSelf() ? 'assistant' : 'user',
            'content' => $message->text(),
            'createdAt' => $message->sentAt()->format(DATE_ATOM),
        ];
    }

    /**
     * @param  array<int, StoredMessage>  $stored
     * @return list<array<string, mixed>>
     */
    protected function mergedClientMessages(Thread $thread, array $stored): array
    {
        return array_values($this->mergedMessages($thread, $stored, static::MAX_MESSAGES)
            ->flatMap(fn (StoredMessage|Message $message): array => $this->clientMessages($message))
            ->all());
    }

    /**
     * @param  array<int, StoredMessage>  $stored
     * @return Collection<int, StoredMessage|Message>
     */
    protected function mergedMessages(Thread $thread, array $stored, int $limit): Collection
    {
        return collect($stored)
            ->concat($this->conversations->messages($thread, $limit)->reverse()->values())
            ->sortBy(fn (StoredMessage|Message $message): string => $this->timestamp($message))
            ->take(-$limit)
            ->values();
    }

    protected function timestamp(StoredMessage|Message $message): string
    {
        $time = $message instanceof Message ? $message->sentAt() : $message->createdAt;

        return $time === null ? '' : Date::instance($time)->utc()->format('Y-m-d H:i:s.u');
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function clientMessages(StoredMessage|Message $message): array
    {
        if ($message instanceof Message) {
            return [$this->handlerMessage($message)];
        }

        $createdAt = $message->createdAt instanceof CarbonInterface ? ['createdAt' => $message->createdAt->format(DATE_ATOM)] : [];
        $parts = $message->role === 'assistant' && $message->steps !== [] ? ['parts' => $this->assistantParts($message)] : [];

        return array_map(
            fn (array $clientMessage): array => $clientMessage + $createdAt + ($clientMessage['role'] === 'assistant' ? $parts : []),
            AgentUserInteraction::toClientState($this->conversationMessages([$message]))['messages'],
        );
    }

    /**
     * @return list<array<string, string>>
     */
    protected function assistantParts(StoredMessage $message): array
    {
        return array_values(collect($message->steps)
            ->flatMap(fn (array $step): array => $this->stepParts($step))
            ->all());
    }

    /**
     * @param  array<string, mixed>  $step
     * @return list<array<string, string>>
     */
    protected function stepParts(array $step): array
    {
        $reasoning = is_string($step['reasoning'] ?? null) ? $step['reasoning'] : '';
        $text = is_string($step['content'] ?? null) ? $step['content'] : '';
        $toolCalls = is_array($step['tool_calls'] ?? null) ? $step['tool_calls'] : [];

        return [
            ...(filled($reasoning) ? [['type' => 'reasoning', 'text' => $reasoning]] : []),
            ...(filled($text) ? [['type' => 'text', 'text' => $text]] : []),
            ...array_values(array_map(fn (array $toolCall): array => ['type' => 'tool', 'toolCallId' => (string) $toolCall['id']], $toolCalls)),
        ];
    }

    /**
     * @return array<int, StoredMessage>
     */
    protected function newestStoredAgentMessages(Thread $thread): array
    {
        $agentConversation = $this->agentConversation($thread);

        if ($agentConversation === null) {
            return [];
        }

        $newest = AgentResolver::newestStoredMessage($this->agentConversations, $agentConversation);

        return $newest instanceof StoredMessage ? [$newest] : [];
    }

    /**
     * @return array<int, StoredMessage>
     */
    protected function storedAgentMessages(?string $agentConversation, int $limit): array
    {
        if ($agentConversation === null || ! $this->agentConversations instanceof PaginatesConversations) {
            return [];
        }

        return array_reverse($this->agentConversations->paginateConversationMessages($agentConversation, $limit)->items());
    }

    /**
     * @param  array<int, StoredMessage>  $stored
     * @return array<int, ConversationMessage>
     */
    protected function conversationMessages(array $stored): array
    {
        return array_map(fn (StoredMessage $message): ConversationMessage => (new ConversationMessage)->forceFill($message->toArray()), $stored);
    }

    /**
     * @return iterable<int, AiMessage>
     */
    protected function agentMessages(?string $agentConversation): iterable
    {
        if ($agentConversation === null) {
            return [];
        }

        return $this->agentConversations->getLatestConversationMessages($agentConversation, static::MAX_MESSAGES);
    }

    protected function agentConversation(Thread $thread): ?string
    {
        return $this->conversations->agentConversation($thread);
    }

    protected function isAgentThread(Thread $thread): bool
    {
        return $this->registrar->get((string) $thread->bot()) instanceof AgentBot;
    }
}
