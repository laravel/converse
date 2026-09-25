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
            'messages' => array_values($this->mergedMessages($thread, $stored, static::MAX_MESSAGES)
                ->flatMap(fn (StoredMessage|Message $message): array => $this->clientMessages($message))
                ->all()),
            'interrupts' => AgentUserInteraction::toClientState($this->conversationMessages($stored))['interrupts'],
        ];
    }

    /**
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

    public function newestUserMessageId(Thread $thread): ?string
    {
        if (! $this->isAgentThread($thread)) {
            return $this->newestHandlerUserMessageId($thread);
        }

        $newest = $this->mergedMessages($thread, $this->storedAgentMessages($this->agentConversation($thread), 1), 1)->first();

        return match (true) {
            $newest instanceof StoredMessage => $newest->role === 'user' ? $newest->id : null,
            $newest instanceof Message => $newest->user()->isSelf() ? null : $newest->id(),
            default => null,
        };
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

    public static function newestStoredMessage(AiConversationStore $store, string $conversationId): ?StoredMessage
    {
        if (! $store instanceof PaginatesConversations) {
            return null;
        }

        return collect($store->paginateConversationMessages($conversationId, 1)->items())->first();
    }

    protected function newestHandlerUserMessageId(Thread $thread): ?string
    {
        $newest = $this->conversations->messages($thread, $thread->bot(), 1)->first();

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
        return array_values($this->conversations->messages($thread, $thread->bot(), static::MAX_MESSAGES)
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
     * @return Collection<int, StoredMessage|Message>
     */
    protected function mergedMessages(Thread $thread, array $stored, int $limit): Collection
    {
        return collect($stored)
            ->concat($this->conversations->messages($thread, $thread->bot(), $limit)->reverse()->values())
            ->sortBy(fn (StoredMessage|Message $message, int $position): array => [$this->timestamp($message), $position])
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

        return array_map(
            fn (array $clientMessage): array => $clientMessage + $createdAt,
            AgentUserInteraction::toClientState($this->conversationMessages([$message]))['messages'],
        );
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
        return $this->conversations->agentConversation((string) $thread->bot(), $thread);
    }

    protected function isAgentThread(Thread $thread): bool
    {
        return $this->registrar->registered((string) $thread->bot())->isAgentBot();
    }
}
