<?php

declare(strict_types=1);

namespace Laravel\Converse\Storage;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\LazyCollection;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\Casts\UtcMicrosecondTimestamp;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Enums\MessageRole;
use Laravel\Converse\Enums\MessageStatus;
use Laravel\Converse\Enums\MessageType;
use Laravel\Converse\Enums\ThreadType;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

class DatabaseConversationStore implements ConversationStore
{
    /** @var class-string<ThreadModel> */
    protected static string $threadModel = ThreadModel::class;

    /** @var class-string<MessageModel> */
    protected static string $messageModel = MessageModel::class;

    /** @return class-string<ThreadModel> */
    public static function threadModel(): string
    {
        return static::$threadModel;
    }

    /** @param  class-string<ThreadModel>  $model */
    public static function useThreadModel(string $model): void
    {
        static::$threadModel = $model;
    }

    /** @return class-string<MessageModel> */
    public static function messageModel(): string
    {
        return static::$messageModel;
    }

    /** @param  class-string<MessageModel>  $model */
    public static function useMessageModel(string $model): void
    {
        static::$messageModel = $model;
    }

    protected const int MAX_PENDING = 50;

    public function __construct(
        protected ThreadCoordinator $coordinator,
    ) {}

    public function subscribe(Thread $thread): void
    {
        $this->threadRow($thread, create: true)->forceFill(['subscribed_at' => Date::now()])->save();
    }

    public function unsubscribe(Thread $thread): void
    {
        $this->threadRow($thread)?->forceFill(['subscribed_at' => null])->save();

        if ($thread->bot() !== null) {
            $this->threadRow($thread->withBot(null))?->forceFill(['subscribed_at' => null])->save();
        }
    }

    public function isSubscribed(Thread $thread): bool
    {
        return static::threadModel()::query()
            ->where(Arr::except($this->threadAttributes($thread), 'bot'))
            ->whereIn('bot', array_unique([$thread->bot() ?? '', '']))
            ->whereNotNull('subscribed_at')
            ->exists();
    }

    public function wasStartedByBot(Thread $thread): bool
    {
        if ($thread->bot() === null || $thread->id() === null) {
            return false;
        }

        $threadRow = static::threadModel()::query()
            ->where($this->threadAttributes($thread->forChannel()))
            ->first();

        return $threadRow instanceof ThreadModel && $threadRow->messages()
            ->where('external_id', $thread->id())
            ->where('role', MessageRole::Bot)
            ->exists();
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(Thread $thread): array
    {
        $meta = $this->ownMeta($thread);

        if ($thread->bot() === null) {
            return $meta;
        }

        return array_filter([...$this->ownMeta($thread->withBot(null)), ...$meta], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    protected function ownMeta(Thread $thread): array
    {
        $meta = $this->threadRow($thread)?->meta;

        return is_array($meta) ? $meta : [];
    }

    public function putMeta(Thread $thread, string $name, mixed $value): void
    {
        $this->coordinator->withMetaLock($thread, function () use ($thread, $name, $value): void {
            $meta = $this->ownMeta($thread);

            $meta[$name] = $value;

            $this->threadRow($thread, create: true)->forceFill(['meta' => $meta])->save();
        });
    }

    public function forgetMeta(Thread $thread, string $name): void
    {
        $this->coordinator->withMetaLock($thread, function () use ($thread, $name): void {
            $meta = $this->ownMeta($thread);

            unset($meta[$name]);

            if ($thread->bot() !== null && array_key_exists($name, $this->ownMeta($thread->withBot(null)))) {
                $meta[$name] = null;
            }

            $this->threadRow($thread, create: true)->forceFill(['meta' => $meta])->save();
        });
    }

    public function agentConversation(Thread $thread): ?string
    {
        $conversationId = $this->threadRow($thread)?->agent_conversation_id;

        return is_string($conversationId) ? $conversationId : null;
    }

    public function putAgentConversation(Thread $thread, string $conversationId): void
    {
        $this->threadRow($thread, create: true)
            ->forceFill(['agent_conversation_id' => $conversationId])
            ->save();
    }

    public function queueUserMessage(Message $message): bool
    {
        $threadRow = $this->threadRow($message->thread(), create: true, directMessage: $message->isDirectMessage());
        $row = $this->messageRow($threadRow, $message->id());

        if (! $row instanceof MessageModel) {
            try {
                $threadRow->messages()->create($this->userMessageAttributes($message));
                $threadRow->touch();

                return true;
            } catch (UniqueConstraintViolationException $exception) {
                $row = $this->messageRow($threadRow, $message->id()) ?? throw $exception;
            }
        }

        if ($row->role === MessageRole::Bot || ! $message->isEdited()) {
            return false;
        }

        if ($row->text === $message->text() && $row->external_edited_at?->equalTo($message->editedAt()) === true) {
            return false;
        }

        $row->forceFill([
            ...$this->userMessageAttributes($message),
            'status' => MessageStatus::Pending,
        ])->save();

        $threadRow->touch();

        return ! $row->trashed();
    }

    public function storeCommand(Command $command): void
    {
        $threadRow = $this->threadRow($command->thread(), create: true, directMessage: $command->isDirectMessage());

        if ($this->messageRow($threadRow, $command->eventId()) instanceof MessageModel) {
            return;
        }

        try {
            $threadRow->messages()->create([
                'role' => MessageRole::User,
                'external_id' => $command->eventId(),
                'external_user' => $command->user()->toArray(),
                'text' => trim('/'.$command->command().' '.$command->text()),
                'type' => MessageType::Command,
                'external_sent_at' => Date::now(),
                'status' => MessageStatus::Completed,
            ]);
        } catch (UniqueConstraintViolationException) {
            return;
        }

        $threadRow->touch();
    }

    /**
     * @param  Collection<int, Attachment>  $attachments
     */
    public function storeBotMessage(SentMessage $sent, string $text, Collection $attachments = new Collection): void
    {
        try {
            $threadRow = $this->threadRow($sent->thread(), create: true);

            if ($sent->id() !== '' && $this->messageRow($threadRow, $sent->id()) instanceof MessageModel) {
                return;
            }

            $threadRow->messages()->create([
                'role' => MessageRole::Bot,
                'external_id' => $sent->id() === '' ? null : $sent->id(),
                'external_user' => new User(id: '', name: $sent->thread()->bot(), isBot: true, isSelf: true)->toArray(),
                'text' => $text,
                'type' => MessageType::Message,
                'attachments' => $attachments,
                'external_sent_at' => Date::now(),
                'status' => MessageStatus::Completed,
            ]);

            $threadRow->touch();
        } catch (QueryException $queryException) {
            report($queryException);
        }
    }

    public function updateBotMessage(Thread $thread, string $messageId, string $text): void
    {
        try {
            $threadRow = $this->threadRow($thread);

            $this->messageRow($threadRow, $messageId)?->forceFill([
                'text' => $text,
                'external_edited_at' => Date::now(),
            ])->save();
        } catch (QueryException $queryException) {
            report($queryException);
        }
    }

    public function deleteBotMessage(Thread $thread, string $messageId): void
    {
        try {
            $row = $this->messageRow($this->threadRow($thread), $messageId);

            if ($row instanceof MessageModel && ! $row->trashed()) {
                $row->delete();
            }
        } catch (QueryException $queryException) {
            report($queryException);
        }
    }

    public function hasSent(Thread $thread, string $messageId): bool
    {
        $threadRows = $this->threadRows($thread->forChannel());

        if ($threadRows->isEmpty()) {
            return false;
        }

        return static::messageModel()::query()
            ->withTrashed()
            ->whereIn('thread_id', $threadRows->keys()->all())
            ->where('external_id', $messageId)
            ->where('role', MessageRole::Bot)
            ->exists();
    }

    public function updateUserMessage(MessageUpdated $event): bool
    {
        if ($event->message()->id() === null) {
            return false;
        }

        $row = $this->messageRow(
            $this->threadRow($event->thread(), directMessage: $event->isDirectMessage()),
            $event->message()->id(),
        );

        if (! $row instanceof MessageModel) {
            return false;
        }

        $row->forceFill([
            'text' => $event->message()->text(),
            'external_edited_at' => $event->message()->editedAt() ?? Date::now(),
            'attachments' => $this->storedAttachments($event->message()),
        ])->save();

        return true;
    }

    public function storeUserMessage(MessageUpdated $event): void
    {
        if ($this->updateUserMessage($event) || $event->message()->id() === null || $event->message()->user()->isSelf()) {
            return;
        }

        $threadRow = $this->threadRow($event->thread(), create: true, directMessage: $event->isDirectMessage());

        try {
            $threadRow->messages()->create([
                ...$this->userMessageAttributes($event->message()),
                'status' => MessageStatus::Completed,
            ]);
        } catch (UniqueConstraintViolationException) {
        }
    }

    public function deleteUserMessage(MessageDeleted $event): void
    {
        $row = $this->messageRow($this->threadRow($event->thread()), $event->messageId());

        if ($row instanceof MessageModel && ! $row->trashed()) {
            $row->delete();
        }
    }

    /**
     * @return Collection<int, Message>
     */
    public function pendingMessages(Thread $thread): Collection
    {
        $threadRow = $this->threadRow($thread);

        if (! $threadRow instanceof ThreadModel) {
            return collect();
        }

        return $this->pendingQuery($threadRow)
            ->orderBy('external_sent_at')
            ->orderBy('id')
            ->limit(static::MAX_PENDING)
            ->get()
            ->map(fn (MessageModel $row): Message => $row->setRelation('thread', $threadRow)->toEvent())
            ->toBase()
            ->values();
    }

    public function hasPendingMessages(Thread $thread): bool
    {
        $threadRow = $this->threadRow($thread);

        return $threadRow instanceof ThreadModel && $this->pendingQuery($threadRow)->exists();
    }

    public function completeUserMessage(Message $message): void
    {
        if ($message->storageId() === null) {
            return;
        }

        static::messageModel()::query()
            ->withTrashed()
            ->whereKey($message->storageId())
            ->where('status', MessageStatus::Pending)
            ->when(
                $message->editedAt(),
                fn (Builder $query, DateTimeImmutable $editedAt): Builder => $query->where('external_edited_at', UtcMicrosecondTimestamp::format($editedAt)),
                fn (Builder $query): Builder => $query->whereNull('external_edited_at'),
            )
            ->update(['status' => MessageStatus::Completed]);
    }

    /**
     * @return LazyCollection<int, Message>
     */
    public function messages(Thread $thread, ?int $limit = null, ?string $cursor = null): LazyCollection
    {
        $threadRows = $this->threadRows($thread)->all();

        if ($threadRows === []) {
            return LazyCollection::empty();
        }

        $query = static::messageModel()::query()->whereIn('thread_id', array_keys($threadRows));

        if ($cursor !== null && $cursor !== '') {
            $seek = (clone $query)->withTrashed()->where('external_id', $cursor)->value('id');

            if ($seek === null) {
                return LazyCollection::empty();
            }

            $query->where('id', '<', $seek);
        }

        $messages = $query->lazyByIdDesc($limit ?? 1000)
            ->map(fn (MessageModel $row): Message => $row->setRelation('thread', $threadRows[$row->thread_id])->toEvent());

        return $limit === null ? $messages : $messages->take($limit);
    }

    /**
     * @return ($create is true ? ThreadModel : ThreadModel|null)
     */
    protected function threadRow(Thread $thread, bool $create = false, ?bool $directMessage = null): ?ThreadModel
    {
        $attributes = $this->threadAttributes($thread);

        $query = static::threadModel()::query();

        $directMessage ??= $thread->isDirectMessage() ? true : null;

        $type = $directMessage === null ? null : ThreadType::fromDirectMessage($directMessage);

        $threadRow = $create
            ? $query->firstOrCreate($attributes, ['type' => $type ?? ThreadType::Channel])
            : $query->where($attributes)->first();

        if ($threadRow !== null && $type instanceof ThreadType && $threadRow->type !== $type) {
            $threadRow->forceFill(['type' => $type])->save();
        }

        return $threadRow;
    }

    /**
     * @return array<string, mixed>
     */
    protected function threadAttributes(Thread $thread): array
    {
        return [
            'bot' => $thread->bot() ?? '',
            'connection' => $thread->connection(),
            'external_id' => $thread->externalId(),
        ];
    }

    /**
     * @return Collection<int, ThreadModel>
     */
    protected function threadRows(Thread $thread): Collection
    {
        return static::threadModel()::query()
            ->where('bot', $thread->bot() ?? '')
            ->where('connection', $thread->connection())
            ->when(
                $thread->id() !== null,
                fn (Builder $query): Builder => $query->where('external_id', $thread->externalId()),
                fn (Builder $query): Builder => $query->where(fn (Builder $nested): Builder => $nested
                    ->where('external_id', $thread->forChannel()->externalId())
                    ->orWhereRaw(
                        "external_id like ? escape '!'",
                        [str_replace(['%', '_'], ['!%', '!_'], $thread->externalIdPrefix()).'%'],
                    )),
            )
            ->get()
            ->keyBy(fn (ThreadModel $threadRow): int => (int) $threadRow->getKey());
    }

    protected function messageRow(?ThreadModel $threadRow, ?string $externalId): ?MessageModel
    {
        if (! $threadRow instanceof ThreadModel || $externalId === null || $externalId === '') {
            return null;
        }

        return $threadRow->messages()
            ->withTrashed()
            ->where('external_id', $externalId)
            ->first();
    }

    /**
     * @return HasMany<MessageModel, ThreadModel>
     */
    protected function pendingQuery(ThreadModel $threadRow): HasMany
    {
        return $threadRow->messages()->where('role', 'user')->where('status', MessageStatus::Pending);
    }

    /**
     * @return Collection<int, Attachment>
     */
    protected function storedAttachments(Message $message): Collection
    {
        return $message->attachments()->concat($message->unavailableAttachments());
    }

    /**
     * @return array<string, mixed>
     */
    protected function userMessageAttributes(Message $message): array
    {
        return [
            'role' => MessageRole::User,
            'external_id' => $message->id(),
            'external_user' => $message->user()->toArray(),
            'text' => $message->text(),
            'type' => MessageType::fromMessage($message),
            'attachments' => $this->storedAttachments($message),
            'external_sent_at' => $message->sentAt(),
            'external_edited_at' => $message->editedAt(),
            'status' => MessageStatus::Pending,
        ];
    }
}
