<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Telegram\Concerns;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

trait ParsesTelegramUpdates
{
    /** @var array<string, string> */
    protected const array MEDIA = [
        'photo' => 'image/jpeg',
        'sticker' => 'image/webp',
        'document' => Attachment::DEFAULT_MIME_TYPE,
        'audio' => Attachment::DEFAULT_MIME_TYPE,
        'voice' => 'audio/ogg',
        'video' => Attachment::DEFAULT_MIME_TYPE,
        'video_note' => 'video/mp4',
        'animation' => Attachment::DEFAULT_MIME_TYPE,
    ];

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|Action|Reaction|Command>
     */
    public function events(array $payload): iterable
    {
        $eventId = isset($payload['update_id']) ? (string) $payload['update_id'] : null;

        $message = $payload['message'] ?? $payload['edited_message'] ?? $payload['channel_post'] ?? $payload['edited_channel_post'] ?? null;

        if (is_array($message)) {
            yield from $this->messageEvents($message, $eventId);
        }

        if (isset($payload['callback_query'])) {
            yield $this->callbackEvent($payload['callback_query'], $eventId);
        }

        if (isset($payload['message_reaction'])) {
            yield from $this->reactionEvents($payload['message_reaction'], $eventId);
        }
    }

    /**
     * @param  array<string, mixed>  $message
     * @return iterable<int, Message|Command>
     */
    protected function messageEvents(array $message, ?string $eventId): iterable
    {
        $thread = $this->thread($message);
        $user = $this->user($message['from'] ?? $message['sender_chat'] ?? $message['chat'] ?? []);
        $text = (string) ($message['text'] ?? $message['caption'] ?? '');
        $isDirectMessage = $this->isPrivateChat($message['chat'] ?? null);

        if ($this->isCommand($message)) {
            [$command, $arguments] = $this->parseCommand($text);

            yield new Command($thread, $command, $user, $arguments, $eventId, $message, $isDirectMessage);

            return;
        }

        yield Message::make(
            thread: $thread,
            text: $text,
            user: $user,
            sentAt: $this->timestamp($message['date']),
        )->withMention($this->isMention($text))
            ->withDirectMessage($isDirectMessage)
            ->withId($this->messageId($thread, (string) ($message['message_id'] ?? '')))
            ->withEventId($eventId)
            ->withEditedAt(isset($message['edit_date']) ? $this->timestamp($message['edit_date']) : null)
            ->withAttachments($this->attachments($message));
    }

    /**
     * @param  array<string, mixed>  $message
     * @return Collection<int, Attachment>
     */
    protected function attachments(array $message): Collection
    {
        foreach (static::MEDIA as $key => $fallback) {
            $media = $message[$key] ?? null;

            if ($key === 'photo') {
                $media = is_array($media) ? end($media) : null;
            }

            if (! is_array($media) || ($media['file_id'] ?? '') === '') {
                continue;
            }

            $mimeType = (string) ($media['mime_type'] ?? $fallback);

            return collect([new Attachment(
                type: AttachmentType::fromMimeType($mimeType),
                mimeType: $mimeType,
                name: $media['file_name'] ?? null,
                size: isset($media['file_size']) ? (int) $media['file_size'] : null,
                id: (string) $media['file_id'],
            )]);
        }

        return collect();
    }

    /**
     * @param  array<string, mixed>  $query
     */
    protected function callbackEvent(array $query, ?string $eventId): Action
    {
        try {
            $this->api('answerCallbackQuery', ['callback_query_id' => (string) ($query['id'] ?? '')]);
        } catch (DriverException|HttpClientException $exception) {
            report($exception);
        }

        $data = (string) ($query['data'] ?? '');
        $segments = explode('|', $data, 2);

        return new Action(
            thread: $this->thread($query['message'] ?? []),
            actionId: $segments[0] === '' ? 'telegram_callback' : $segments[0],
            user: $this->user($query['from'] ?? []),
            value: $segments[1] ?? null,
            messageId: isset($query['message']['message_id']) ? (string) $query['message']['message_id'] : null,
            eventId: $eventId,
            raw: $query,
            isDirectMessage: $this->isPrivateChat($query['message']['chat'] ?? null),
        );
    }

    /**
     * @param  array<string, mixed>  $update
     * @return iterable<int, Reaction>
     */
    protected function reactionEvents(array $update, ?string $eventId): iterable
    {
        $old = $this->reactionEmojis($update['old_reaction'] ?? []);
        $new = $this->reactionEmojis($update['new_reaction'] ?? []);

        foreach (array_diff($new, $old) as $emoji) {
            yield $this->reactionEvent($update, $emoji, true, $eventId === null ? null : $eventId.':added:'.$emoji);
        }

        foreach (array_diff($old, $new) as $emoji) {
            yield $this->reactionEvent($update, $emoji, false, $eventId === null ? null : $eventId.':removed:'.$emoji);
        }
    }

    /**
     * @return array<int, string>
     */
    protected function reactionEmojis(mixed $reactions): array
    {
        return collect((array) $reactions)
            ->map(fn (mixed $reaction): string => match (data_get($reaction, 'type')) {
                'emoji' => (string) data_get($reaction, 'emoji', ''),
                'custom_emoji' => 'custom_emoji:'.data_get($reaction, 'custom_emoji_id', ''),
                default => '',
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $update
     */
    protected function reactionEvent(array $update, string $emoji, bool $added, ?string $eventId): Reaction
    {
        return new Reaction(
            thread: $this->thread($update),
            emoji: $emoji,
            user: $this->user($update['user'] ?? $update['actor_chat'] ?? []),
            messageId: isset($update['message_id']) ? (string) $update['message_id'] : null,
            added: $added,
            eventId: $eventId,
            raw: $update,
            isDirectMessage: $this->isPrivateChat($update['chat'] ?? null),
        );
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function thread(array $message): Thread
    {
        return new Thread(
            $this->connection(),
            (string) ($message['chat']['id'] ?? ''),
            isset($message['message_thread_id']) ? (string) $message['message_thread_id'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function user(array $data): User
    {
        return new User(
            id: (string) ($data['id'] ?? ''),
            name: Str::trim(($data['first_name'] ?? '').' '.($data['last_name'] ?? '')) ?: ($data['title'] ?? null),
            username: $data['username'] ?? null,
            isBot: (bool) ($data['is_bot'] ?? false),
            isSelf: $this->isSelf($data),
        );
    }

    /**
     * @param  array<string, mixed>  $user
     */
    protected function isSelf(array $user): bool
    {
        $username = Str::lower($this->botUsername());

        return $username !== ''
            && (bool) ($user['is_bot'] ?? false)
            && Str::lower(Str::ltrim((string) ($user['username'] ?? ''), '@')) === $username;
    }

    protected function botUsername(): string
    {
        return Str::ltrim((string) ($this->config['bot_username'] ?? ''), '@');
    }

    protected function messageId(Thread $thread, string $messageId): string
    {
        return $thread->channel()->id().':'.$messageId;
    }

    protected function timestamp(mixed $timestamp): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestamp((int) $timestamp, 'UTC');
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function isCommand(array $message): bool
    {
        $entities = isset($message['text']) ? $message['entities'] ?? [] : $message['caption_entities'] ?? [];
        $hasLeadingCommand = array_any(
            (array) $entities,
            fn (array $entity): bool => ($entity['type'] ?? null) === 'bot_command'
                && ($entity['offset'] ?? null) === 0,
        );

        if (! $hasLeadingCommand) {
            return false;
        }

        [$command] = $this->splitCommand((string) ($message['text'] ?? $message['caption'] ?? ''));

        $target = Str::after($command, '@');

        if (! Str::contains($command, '@') || $target === '') {
            return true;
        }

        $username = Str::lower($this->botUsername());

        return $username !== '' && Str::lower($target) === $username;
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function parseCommand(string $text): array
    {
        [$command, $arguments] = $this->splitCommand($text);

        return [Str::ltrim(Str::before($command, '@'), '/'), Str::trim($arguments)];
    }

    protected function isPrivateChat(mixed $chat): bool
    {
        return data_get($chat, 'type') === 'private';
    }

    protected function isMention(string $text): bool
    {
        $username = $this->botUsername();

        return $username !== '' && preg_match('/@'.preg_quote($username, '/').'(?![a-z0-9_-])/iu', $text) === 1;
    }
}
