<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Illuminate\Container\Container;
use Laravel\Ai\AgentUserInteraction\AgentUserInteraction;
use Laravel\Ai\Contracts\ConversationStore as AiConversationStore;
use Laravel\Ai\Contracts\PaginatesConversations;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Storage\StoredMessage;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Thread;

class WebTranscript
{
    protected const int MAX_MESSAGES = 50;

    public function __construct(protected ConversationStore $conversations) {}

    /**
     * @return array{messages: list<array<string, mixed>>, interrupts: list<array<string, mixed>>}
     */
    public function state(?string $agentConversation): array
    {
        return AgentUserInteraction::toClientState($this->messages($agentConversation));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function snapshot(Thread $thread, string $runId): array
    {
        $state = $this->state($this->conversations->agentConversation((string) $thread->bot(), $thread));

        return [
            ['type' => 'RUN_STARTED', 'threadId' => $thread->id(), 'runId' => $runId],
            ['type' => 'MESSAGES_SNAPSHOT', 'messages' => $state['messages']],
            ['type' => 'RUN_FINISHED', 'threadId' => $thread->id(), 'runId' => $runId, ...$this->outcome($state['interrupts'])],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $interrupts
     * @return array<string, mixed>
     */
    protected function outcome(array $interrupts): array
    {
        return $interrupts === [] ? [] : ['outcome' => ['type' => 'interrupt', 'interrupts' => $interrupts]];
    }

    /**
     * @return iterable<int, Message|ConversationMessage>
     */
    protected function messages(?string $agentConversation): iterable
    {
        if ($agentConversation === null) {
            return [];
        }

        /** @var AiConversationStore $store */
        $store = Container::getInstance()->make(AiConversationStore::class);

        if (! $store instanceof PaginatesConversations) {
            return $store->getLatestConversationMessages($agentConversation, static::MAX_MESSAGES);
        }

        return collect($store->paginateConversationMessages($agentConversation, static::MAX_MESSAGES)->items())
            ->reverse()
            ->map(fn (StoredMessage $message): ConversationMessage => (new ConversationMessage)->forceFill($message->toArray()))
            ->values();
    }
}
