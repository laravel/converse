<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Support\Str;
use Laravel\Ai\AgentUserInteraction\Chat;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\ConversationStore as AiConversationStore;
use Laravel\Ai\Contracts\PaginatesConversations;
use Laravel\Ai\Contracts\VerifiesConversationOwnership;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Storage\StoredMessage;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\Turn;
use Laravel\Converse\Runs\RunEventWriter;
use Laravel\Converse\Thread;
use Throwable;

class AgentTurn implements Turn
{
    protected ?AgentEventStream $stream = null;

    public function __construct(
        protected Agent $agent,
        protected Chat $input,
        protected Thread $thread,
        protected string $runId,
        protected ?object $participant = null,
        protected ?string $conversationId = null,
        protected ?string $userMessageId = null,
    ) {}

    public function name(): string
    {
        return $this->agent::class;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recordPrompt(): array
    {
        $this->continueConversation();

        $message = $this->input->message();

        if (! $message instanceof UserMessage) {
            return [];
        }

        $this->userMessageId = $this->storePrompt($message);

        return $this->promptEvents($this->userMessageId ?? (string) Str::uuid7(), $message->content ?? '');
    }

    public function conversationId(): ?string
    {
        return $this->conversationId;
    }

    public function userMessageId(): ?string
    {
        return $this->userMessageId;
    }

    public function run(RunEventWriter $events): void
    {
        $this->continueRecordedConversation();

        $stream = $this->stream();

        $this->withRecordedPrompt(function () use ($stream, $events): void {
            foreach ($stream->events($this->agent->stream($this->input)) as $event) {
                $events->write($event);
            }
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function failed(Throwable $exception): array
    {
        return iterator_to_array($this->stream()->errorEvents($exception), false);
    }

    protected function stream(): AgentEventStream
    {
        return $this->stream ??= new AgentEventStream($this->thread->id(), $this->runId);
    }

    protected function continueRecordedConversation(): void
    {
        if ($this->conversationId === null || ! AgentRunner::remembersConversations($this->agent)) {
            return;
        }

        $this->agent->continue($this->conversationId, as: $this->participant);
    }

    protected function continueConversation(): void
    {
        if ($this->participant === null || ! AgentRunner::remembersConversations($this->agent)) {
            return;
        }

        $bot = (string) $this->thread->bot();
        $conversationId = $this->conversations()->agentConversation($bot, $this->thread);

        if ($conversationId === null) {
            [$type, $key] = $this->participantKeys();

            $conversationId = $this->aiConversations()->storeConversation($type, $key, $this->title());

            $this->conversations()->putAgentConversation($bot, $this->thread, $conversationId);
        }

        if (! $this->belongsToParticipant($conversationId)) {
            throw new AuthorizationException('This conversation belongs to someone else.');
        }

        $this->agent->continue($conversationId, as: $this->participant);

        $this->conversationId = $conversationId;
    }

    protected function storePrompt(UserMessage $message): ?string
    {
        if ($this->conversationId === null) {
            return null;
        }

        [$type, $key] = $this->participantKeys();

        return $this->unansweredPrompt($message)
            ?? $this->aiConversations()->storeUserMessage($this->conversationId, $type, $key, $this->agent::class, $message);
    }

    protected function unansweredPrompt(UserMessage $message): ?string
    {
        $store = $this->aiConversations();

        if (! $store instanceof PaginatesConversations) {
            return null;
        }

        $newest = $store->paginateConversationMessages((string) $this->conversationId, 1)->items()[0] ?? null;

        return $newest instanceof StoredMessage
            && $newest->role === 'user'
            && $newest->content === $message->content
            && count($newest->attachments) === $message->attachments->count()
                ? $newest->id
                : null;
    }

    protected function withRecordedPrompt(Closure $callback): void
    {
        if ($this->conversationId === null || $this->userMessageId === null) {
            $callback();

            return;
        }

        $container = Container::getInstance();
        $store = $container->make(AiConversationStore::class);

        $container->instance(AiConversationStore::class, new RecordedPromptConversationStore(
            $store, $this->conversationId, $this->userMessageId, $this->input->message()->content ?? '',
        ));

        try {
            $callback();
        } finally {
            $container->instance(AiConversationStore::class, $store);
        }
    }

    protected function belongsToParticipant(string $conversationId): bool
    {
        $store = $this->aiConversations();

        return ! $store instanceof VerifiesConversationOwnership
            || $store->conversationBelongsTo($conversationId, ...$this->participantKeys());
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function promptEvents(string $messageId, string $content): array
    {
        return [
            ['type' => 'TEXT_MESSAGE_START', 'messageId' => $messageId, 'role' => 'user'],
            ['type' => 'TEXT_MESSAGE_CONTENT', 'messageId' => $messageId, 'delta' => $content],
            ['type' => 'TEXT_MESSAGE_END', 'messageId' => $messageId],
        ];
    }

    /**
     * @return array{string, string|int}
     */
    protected function participantKeys(): array
    {
        $participant = (object) $this->participant;

        return [Conversation::participantType($participant), Conversation::participantKey($participant)];
    }

    protected function title(): string
    {
        return Str::limit($this->input->message()->content ?? '', 100, preserveWords: true);
    }

    protected function conversations(): ConversationStore
    {
        return Container::getInstance()->make(ConversationStore::class);
    }

    protected function aiConversations(): AiConversationStore
    {
        return Container::getInstance()->make(AiConversationStore::class);
    }
}
