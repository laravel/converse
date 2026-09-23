<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;

interface ConversationStore
{
    public function subscribe(Thread $thread, ?string $bot = null): void;

    public function unsubscribe(Thread $thread, ?string $bot = null): void;

    public function isSubscribed(Thread $thread, ?string $bot = null): bool;

    public function startedThread(string $bot, Thread $thread): bool;

    /**
     * @return array<string, mixed>
     */
    public function meta(Thread $thread, ?string $bot = null): array;

    public function putMeta(Thread $thread, string $name, mixed $value, ?string $bot = null): void;

    public function forgetMeta(Thread $thread, string $name, ?string $bot = null): void;

    public function agentConversation(string $bot, Thread $thread): ?string;

    public function putAgentConversation(string $bot, Thread $thread, string $conversationId): void;

    /**
     * @return array<string, string>
     */
    public function agentConversations(string $bot, Thread $channel): array;

    public function appendUserMessage(string $bot, Message $message): bool;

    public function storeCommand(string $bot, Command $command): bool;

    /**
     * @param  Collection<int, Attachment>  $attachments
     */
    public function storeBotMessage(?string $bot, SentMessage $sent, string $text, Collection $attachments = new Collection): void;

    public function updateBotMessage(?string $bot, Thread $thread, string $messageId, string $text): void;

    public function deleteBotMessage(?string $bot, Thread $thread, string $messageId): void;

    public function isBotMessage(Thread $thread, string $messageId, ?string $bot = null): bool;

    public function updateUserMessage(string $bot, MessageUpdated $event, bool $create = true): void;

    public function deleteUserMessage(string $bot, MessageDeleted $event): void;

    /**
     * @return Collection<int, Message>
     */
    public function pendingMessages(string $bot, Thread $thread): Collection;

    public function hasPendingMessages(string $bot, Thread $thread): bool;

    public function completeUserMessage(string $bot, Message $message): void;

    /**
     * @return LazyCollection<int, Message>
     */
    public function messages(Thread $thread, ?string $bot = null, ?int $limit = null, ?string $cursor = null): LazyCollection;
}
