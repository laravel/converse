<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Telegram;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Laravel\Converse\Attachment;
use Laravel\Converse\Attachments\AttachmentDownloader;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Channel;
use Laravel\Converse\Contracts\Drivers\ReceivesWebhooks;
use Laravel\Converse\Contracts\Drivers\SupportsAddReactions;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteMessages;
use Laravel\Converse\Contracts\Drivers\SupportsDownloadAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsEditMessages;
use Laravel\Converse\Contracts\Drivers\SupportsFindChannels;
use Laravel\Converse\Contracts\Drivers\SupportsGetChannels;
use Laravel\Converse\Contracts\Drivers\SupportsOpenDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsRemoveReactions;
use Laravel\Converse\Contracts\Drivers\SupportsSendAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateStatuses;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Drivers\Telegram\Concerns\CallsTelegramApi;
use Laravel\Converse\Drivers\Telegram\Concerns\ParsesTelegramUpdates;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;
use Throwable;

class TelegramDriver extends Driver implements ReceivesWebhooks, SupportsAddReactions, SupportsDeleteMessages, SupportsDownloadAttachments, SupportsEditMessages, SupportsFindChannels, SupportsGetChannels, SupportsOpenDirectMessages, SupportsRemoveReactions, SupportsSendAttachments, SupportsUpdateStatuses
{
    use CallsTelegramApi;
    use ParsesTelegramUpdates;

    public function verify(Request $request): bool
    {
        $secret = $this->token('webhook_secret');

        return $secret !== ''
            && hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token'));
    }

    public function downloadAttachment(Attachment $attachment, int $maxBytes, int $timeout): string
    {
        $fileId = (string) $attachment->id();

        try {
            $path = (string) ($this->api('getFile', ['file_id' => $fileId])['file_path'] ?? '');

            if ($path === '' || Str::startsWith($path, '/') || Str::contains($path, ['..', '\\'])) {
                throw new AttachmentException("Telegram returned an unusable path for the attachment [{$fileId}].");
            }

            return Container::getInstance()->make(AttachmentDownloader::class)->fetch($this->fileUrl($path), [], $maxBytes, $timeout);
        } catch (AttachmentException $attachmentException) {
            throw $this->scrubbed($attachmentException);
        } catch (Throwable) {
            throw new AttachmentException("Unable to download the Telegram attachment [{$fileId}].");
        }
    }

    public function sendAttachment(Thread $thread, Attachment $attachment, Card|Markdown|string|null $caption = null): SentMessage
    {
        $field = match ($attachment->type()) {
            AttachmentType::Image => 'photo',
            AttachmentType::Audio => 'audio',
            AttachmentType::Video => 'video',
            AttachmentType::Document => 'document',
        };

        $params = [
            ...$this->target($thread),
            ...Arr::whereNotNull(['caption' => $caption === null ? null : $this->caption($caption)]),
        ];

        $result = $this->isRemote($attachment)
            ? $this->api('send'.Str::studly($field), [...$params, $field => (string) $attachment->url()])
            : $this->apiWithFile('send'.Str::studly($field), $params, $field, $attachment);

        return new SentMessage($thread, (string) ($result['message_id'] ?? ''), $result);
    }

    protected function isRemote(Attachment $attachment): bool
    {
        return ! $attachment->hasContents()
            && ! $attachment->isStored()
            && Str::startsWith((string) $attachment->url(), ['http://', 'https://']);
    }

    protected function caption(Card|Markdown|string $caption): string
    {
        return $caption instanceof Card ? $caption->fallbackText() : (string) $caption;
    }

    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        return $this->forThread($thread, function () use ($thread, $content): SentMessage {
            $result = $this->isRichCard($content)
                ? $this->sendRichCard('sendRichMessage', 'sendMessage', $content, $this->target($thread))
                : $this->apiWithMarkdown(
                    'sendMessage',
                    [...$this->params($content), ...$this->target($thread)],
                    $content instanceof Markdown ? $content->content() : null,
                );

            return new SentMessage($thread, (string) ($result['message_id'] ?? ''), $result);
        });
    }

    /**
     * @phpstan-assert-if-true Card $content
     */
    protected function isRichCard(Card|Markdown|string $content): bool
    {
        return $content instanceof Card && ! array_key_exists('telegram', $content->raw());
    }

    /**
     * @param  array<string, mixed>  $target
     * @return array<string, mixed>
     */
    protected function sendRichCard(string $method, string $fallbackMethod, Card $card, array $target): array
    {
        try {
            return $this->api($method, [...RichMessageRenderer::render($card), ...$target]);
        } catch (DriverRequestException $driverRequestException) {
            if (! $this->unsupportedRichMessage($driverRequestException)) {
                throw $driverRequestException;
            }

            return $this->apiWithMarkdown($fallbackMethod, [...KeyboardRenderer::render($card), ...$target]);
        }
    }

    protected function unsupportedRichMessage(DriverRequestException $requestException): bool
    {
        return Str::contains(
            Str::lower((string) $requestException->response()->json('description')),
            ['method not found', 'unsupported', 'rich_message', 'parse entities', "can't find end"],
        );
    }

    public function openDirectMessage(string $recipient): Thread
    {
        return new Thread($this->connection(), $recipient, directMessage: true);
    }

    public function editMessage(Thread $thread, string $messageId, Card|Markdown|string $content): SentMessage
    {
        return $this->forThread($thread, function () use ($thread, $messageId, $content): SentMessage {
            $target = ['chat_id' => $thread->channel()->id(), 'message_id' => $this->messageTarget($messageId)];

            $result = $this->isRichCard($content)
                ? $this->sendRichCard('editMessageText', 'editMessageText', $content, $target)
                : $this->apiWithMarkdown('editMessageText', [...$this->params($content), ...$target], $content instanceof Markdown ? $content->content() : null);

            return new SentMessage($thread, $messageId, $result);
        });
    }

    public function deleteMessage(Thread $thread, string $messageId): void
    {
        $this->api('deleteMessage', [
            'chat_id' => $thread->channel()->id(),
            'message_id' => $this->messageTarget($messageId),
        ]);
    }

    public function addReaction(Thread $thread, string $messageId, Emoji|string $emoji): void
    {
        $this->api('setMessageReaction', [
            'chat_id' => $thread->channel()->id(),
            'message_id' => $this->messageTarget($messageId),
            'reaction' => [['type' => 'emoji', 'emoji' => Emoji::unicode($emoji)]],
        ]);
    }

    public function removeReaction(Thread $thread, string $messageId, Emoji|string $emoji): void
    {
        $this->api('setMessageReaction', [
            'chat_id' => $thread->channel()->id(),
            'message_id' => $this->messageTarget($messageId),
            'reaction' => [],
        ]);
    }

    public function updateStatus(Thread $thread, ThreadStatus|string|null $status = null): void
    {
        if ($status === ThreadStatus::Idle) {
            return;
        }

        $this->api('sendChatAction', [...$this->target($thread), 'action' => 'typing']);
    }

    public function getChannel(string $id): Channel
    {
        $chat = $this->api('getChat', ['chat_id' => $id]);
        $private = $this->isPrivateChat($chat);

        return $this->channel($chat, $id, $private ? null : $this->memberCount($id));
    }

    /**
     * @param  array<string, mixed>  $chat
     */
    protected function channel(array $chat, string $id, ?int $memberCount, ?Closure $resolver = null): Channel
    {
        $name = $chat['title'] ?? $chat['username'] ?? $chat['first_name'] ?? null;

        return new Channel(
            id: (string) ($chat['id'] ?? $id),
            name: $name === null ? null : (string) $name,
            isDirectMessage: $this->isPrivateChat($chat),
            memberCount: $memberCount,
            resolver: $resolver,
        );
    }

    protected function memberCount(string $id): ?int
    {
        $result = array_values($this->api('getChatMemberCount', ['chat_id' => $id]));

        return $result === [] ? null : (int) $result[0];
    }

    public function findChannel(string $name): ?Channel
    {
        try {
            $chat = $this->api('getChat', ['chat_id' => '@'.ltrim($name, '#@')]);
        } catch (DriverRequestException $driverRequestException) {
            if (! Str::contains(Str::lower((string) $driverRequestException->response()->json('description')), ['not found', 'invalid'])) {
                throw $driverRequestException;
            }

            return null;
        }

        $id = $chat['id'] ?? null;

        return $id === null ? null : $this->channel($chat, (string) $id, null, fn (): Channel => $this->getChannel((string) $id));
    }

    public function mention(User|string $user): Markdown
    {
        $username = $user instanceof User ? $user->username() : null;

        if ($username !== null) {
            return Markdown::make('@'.Str::ltrim($username, '@'));
        }

        $id = $this->userId($user);
        $label = $user instanceof User ? $user->name() ?? $id : $id;

        return Markdown::make('['.Str::remove(['[', ']'], $label)."](tg://user?id={$id})");
    }

    /**
     * @return array<string, mixed>
     */
    protected function target(Thread $thread): array
    {
        return Arr::whereNotNull([
            'chat_id' => $thread->channel()->id(),
            'message_thread_id' => $thread->id() === null ? null : (int) $thread->id(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function params(Card|Markdown|string $content): array
    {
        $params = match (true) {
            $content instanceof Card => KeyboardRenderer::render($content),
            $content instanceof Markdown => ['text' => MarkdownRenderer::render($content->content()), 'parse_mode' => 'MarkdownV2'],
            default => ['text' => $content],
        };
        unset($params['chat_id'], $params['message_thread_id'], $params['message_id']);

        return $params;
    }

    protected function messageTarget(string $messageId): int
    {
        return (int) Str::afterLast($messageId, ':');
    }
}
