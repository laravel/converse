<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Slack\Concerns;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Drivers\Slack\BlockKitRenderer;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Exceptions\ConverseException;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

trait ParsesSlackEvents
{
    /** @var array<int, string> */
    protected const array IGNORED_SUBTYPES = [
        'message_replied',
        'tombstone',
        'ekm_access_denied',
        'channel_join',
        'channel_leave',
        'channel_topic',
        'channel_purpose',
        'channel_name',
        'channel_archive',
        'channel_unarchive',
        'group_join',
        'group_leave',
        'group_topic',
        'group_purpose',
        'group_name',
        'group_archive',
        'group_unarchive',
    ];

    /** @var array<int, string> */
    protected const array IGNORED_FILE_MODES = ['tombstone', 'hidden_by_limit'];

    protected string $botId = '';

    protected string $botUserId = '';

    protected string $appId = '';

    protected bool $botIdentityResolved = false;

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, BotEvent>
     */
    public function events(array $payload): iterable
    {
        if (isset($payload['payload']) && is_string($payload['payload'])) {
            $payload = (array) json_decode($payload['payload'], true);
        }

        if (isset($payload['command'])) {
            yield $this->commandEvent($payload);

            return;
        }

        if (($payload['type'] ?? null) === 'block_actions') {
            yield from $this->actionEvents($payload);

            return;
        }

        if (($payload['type'] ?? null) === 'event_callback') {
            yield from $this->callbackEvents($payload);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message|MessageUpdated|MessageDeleted|Reaction>
     */
    protected function callbackEvents(array $payload): iterable
    {
        $event = (array) ($payload['event'] ?? []);
        $botUserId = (string) data_get($payload, 'authorizations.0.user_id', '');
        $eventId = isset($payload['event_id']) ? (string) $payload['event_id'] : null;
        $appId = (string) ($payload['api_app_id'] ?? '');

        if ($botUserId !== '') {
            $this->botUserId = $botUserId;
        }

        if ($appId !== '') {
            $this->appId = $appId;
        }

        yield from match ($event['type'] ?? null) {
            'app_mention' => [$this->messageEvent($event, $botUserId, $eventId, isMention: true)],
            'message' => $this->plainMessageEvents($event, $botUserId, $eventId),
            'reaction_added' => [$this->reactionEvent($event, $botUserId)],
            'reaction_removed' => [$this->reactionEvent($event, $botUserId, added: false)],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $event
     * @return iterable<int, Message|MessageUpdated|MessageDeleted>
     */
    protected function plainMessageEvents(array $event, string $botUserId, ?string $eventId): iterable
    {
        if (($event['subtype'] ?? null) === 'message_changed') {
            $message = (array) ($event['message'] ?? []);

            if (($event['channel'] ?? '') !== '' && ($message['ts'] ?? '') !== '') {
                yield ($message['subtype'] ?? null) === 'tombstone'
                    ? $this->messageDeletedEvent($event, $botUserId, $eventId)
                    : $this->messageUpdatedEvent($event, $botUserId, $eventId);
            }

            return;
        }

        if (($event['subtype'] ?? null) === 'message_deleted') {
            $previous = (array) ($event['previous_message'] ?? []);

            if (($event['channel'] ?? '') !== '' && (($event['deleted_ts'] ?? $previous['ts'] ?? '') !== '')) {
                yield $this->messageDeletedEvent($event, $botUserId, $eventId);
            }

            return;
        }

        if (($event['hidden'] ?? false) === true || in_array($event['subtype'] ?? null, static::IGNORED_SUBTYPES, true)) {
            return;
        }

        yield $this->messageEvent(
            $event,
            $botUserId,
            $eventId,
            isMention: $botUserId !== '' && Str::contains((string) ($event['text'] ?? ''), "<@{$botUserId}>"),
        );
    }

    /** @param  array<string, mixed>  $event */
    protected function messageUpdatedEvent(array $event, string $botUserId, ?string $eventId): MessageUpdated
    {
        $message = (array) ($event['message'] ?? []);
        $channel = (string) ($event['channel'] ?? '');
        $threadTs = $message['thread_ts'] ?? $message['ts'] ?? null;
        $thread = new Thread($this->connection(), $channel, $threadTs);

        return new MessageUpdated(
            $this->normalizeMessage($message, $thread, $eventId, isDirectMessage: $this->isDirectMessage($event), authorizedUserId: isset($message['user']) ? $botUserId : ''),
        );
    }

    /** @param  array<string, mixed>  $event */
    protected function messageDeletedEvent(array $event, string $botUserId, ?string $eventId): MessageDeleted
    {
        $previous = (array) ($event['previous_message'] ?? []);
        $message = (array) ($event['message'] ?? []);
        $messageId = (string) ($event['deleted_ts'] ?? $previous['ts'] ?? $message['ts'] ?? '');
        $channel = (string) ($event['channel'] ?? '');
        $threadTs = $previous['thread_ts'] ?? $previous['ts'] ?? $message['thread_ts'] ?? $message['ts'] ?? ($messageId !== '' ? $messageId : null);
        $thread = new Thread($this->connection(), $channel, $threadTs);
        $userId = (string) ($previous['user'] ?? '');

        return new MessageDeleted(
            thread: $thread,
            messageId: $messageId,
            user: new User($userId, isSelf: $userId !== '' && $userId === $botUserId),
            deletedAt: $this->timestamp((string) ($event['event_ts'] ?? $event['ts'] ?? '')),
            eventId: $eventId,
            raw: $event,
            isDirectMessage: $this->isDirectMessage($event),
        );
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function messageEvent(array $event, string $botUserId, ?string $eventId, bool $isMention): Message
    {
        $channel = (string) ($event['channel'] ?? '');
        $ts = (string) ($event['ts'] ?? '');
        $thread = new Thread($this->connection(), $channel, $event['thread_ts'] ?? ($ts !== '' ? $ts : null));

        return $this->normalizeMessage(
            $event,
            $thread,
            $eventId,
            $isMention,
            $this->isDirectMessage($event),
            isset($event['user']) ? $botUserId : '',
        );
    }

    /** @param  array<string, mixed>  $event */
    protected function isDirectMessage(array $event): bool
    {
        return ($event['channel_type'] ?? null) === 'im';
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function normalizeMessage(array $message, Thread $thread, ?string $eventId = null, bool $isMention = false, bool $isDirectMessage = false, string $authorizedUserId = ''): Message
    {
        $ts = (string) ($message['ts'] ?? '');
        $userId = (string) ($message['user'] ?? $message['bot_id'] ?? '');
        $botId = (string) ($message['bot_id'] ?? '');
        $appId = (string) (data_get($message, 'bot_profile.app_id') ?? $message['app_id'] ?? '');

        return Message::make(
            thread: $thread,
            text: (string) ($message['text'] ?? ''),
            user: new User(
                id: $userId,
                name: $message['username'] ?? null,
                isBot: $botId !== '',
                isSelf: $this->isSelf($userId, $botId, $appId, $authorizedUserId),
            ),
            sentAt: $this->timestamp($ts),
        )->withMention($isMention)
            ->withDirectMessage($isDirectMessage)
            ->withId($ts !== '' ? $ts : null)
            ->withEventId($eventId)
            ->withEditedAt($this->editedAt($message))
            ->withAttachments($this->attachments($message));
    }

    /**
     * @param  array<string, mixed>  $message
     * @return Collection<int, Attachment>
     */
    protected function attachments(array $message): Collection
    {
        return collect((array) ($message['files'] ?? []))
            ->filter(fn (mixed $file): bool => is_array($file)
                && ($file['url_private'] ?? '') !== ''
                && ! in_array($file['mode'] ?? null, static::IGNORED_FILE_MODES, true))
            ->map(fn (array $file): Attachment => new Attachment(
                type: AttachmentType::fromMimeType($mimeType = (string) ($file['mimetype'] ?? Attachment::DEFAULT_MIME_TYPE)),
                mimeType: $mimeType,
                name: $file['name'] ?? null,
                size: isset($file['size']) ? (int) $file['size'] : null,
                id: (string) ($file['id'] ?? '') ?: null,
                url: (string) $file['url_private'],
            ))
            ->values();
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function reactionEvent(array $event, string $botUserId, bool $added = true): Reaction
    {
        $item = (array) ($event['item'] ?? []);
        $ts = (string) ($item['ts'] ?? '');
        $userId = (string) ($event['user'] ?? '');

        return new Reaction(
            thread: new Thread($this->connection(), (string) ($item['channel'] ?? ''), $ts !== '' ? $ts : null),
            emoji: (string) ($event['reaction'] ?? ''),
            user: new User($userId, isSelf: $userId !== '' && $userId === ($botUserId !== '' ? $botUserId : $this->botUserId)),
            messageId: $ts !== '' ? $ts : null,
            added: $added,
            eventId: isset($event['event_ts']) ? (string) $event['event_ts'] : null,
            raw: $event,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Action>
     */
    protected function actionEvents(array $payload): iterable
    {
        $container = (array) ($payload['container'] ?? []);
        $message = (array) ($payload['message'] ?? []);
        $channel = (string) ($payload['channel']['id'] ?? $container['channel_id'] ?? '');
        $messageId = $message['ts'] ?? $container['message_ts'] ?? null;
        $threadTs = $message['thread_ts'] ?? $container['thread_ts'] ?? $messageId;
        $user = $this->interactivityUser($payload);

        foreach ($payload['actions'] ?? [] as $action) {
            $actionId = (string) ($action['action_id'] ?? '');

            if (str_starts_with($actionId, BlockKitRenderer::LINK_ACTION_PREFIX)) {
                continue;
            }

            yield new Action(
                thread: new Thread($this->connection(), $channel, $threadTs),
                actionId: $actionId,
                user: $user,
                value: $action['value'] ?? $action['selected_option']['value'] ?? null,
                messageId: $messageId,
                eventId: isset($action['action_ts']) ? (string) $action['action_ts'] : null,
                raw: $payload,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function commandEvent(array $payload): Command
    {
        return new Command(
            thread: new Thread($this->connection(), (string) ($payload['channel_id'] ?? '')),
            command: Str::ltrim((string) $payload['command'], '/'),
            user: new User(
                id: (string) ($payload['user_id'] ?? ''),
                username: $payload['user_name'] ?? null,
            ),
            text: (string) ($payload['text'] ?? ''),
            eventId: isset($payload['trigger_id']) ? (string) $payload['trigger_id'] : null,
            raw: $payload,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function interactivityUser(array $payload): User
    {
        $user = (array) ($payload['user'] ?? []);

        return new User(
            id: (string) ($user['id'] ?? ''),
            name: $user['name'] ?? null,
            username: $user['username'] ?? null,
        );
    }

    protected function isSelf(string $userId, string $botId, string $appId, string $authorizedUserId): bool
    {
        if ($authorizedUserId !== '') {
            return $userId === $authorizedUserId;
        }

        if ($appId !== '' && $appId === $this->appId) {
            return true;
        }

        $this->resolveBotIdentity();

        return ($userId !== '' && $userId === $this->botUserId)
            || ($botId !== '' && $botId === $this->botId)
            || ($appId !== '' && $appId === $this->appId);
    }

    protected function resolveBotIdentity(): void
    {
        if ($this->botIdentityResolved) {
            return;
        }

        $this->botId = (string) ($this->config['bot_id'] ?? '');

        try {
            $result = $this->api('auth.test', []);
        } catch (HttpClientException|ConverseException $exception) {
            report($exception);

            return;
        }

        $this->botIdentityResolved = true;
        $this->botId = $this->botId !== '' ? $this->botId : (string) ($result['bot_id'] ?? '');
        $this->botUserId = $this->botUserId !== '' ? $this->botUserId : (string) ($result['user_id'] ?? '');
        $this->appId = $this->appId !== '' ? $this->appId : (string) ($result['app_id'] ?? '');
    }

    protected function timestamp(string $timestamp): CarbonImmutable
    {
        [$seconds, $microseconds] = array_pad(explode('.', $timestamp, 2), 2, '0');

        return CarbonImmutable::createFromTimestamp((int) $seconds, 'UTC')
            ->addMicroseconds((int) str_pad($microseconds, 6, '0'));
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function editedAt(array $message): ?CarbonImmutable
    {
        $timestamp = (string) data_get($message, 'edited.ts', '');

        return $timestamp === '' ? null : $this->timestamp($timestamp);
    }
}
