<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Slack;

use Generator;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Laravel\Converse\Attachment;
use Laravel\Converse\Attachments\AttachmentDownloader;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\IssuesWebhookSecrets;
use Laravel\Converse\Contracts\Drivers\SupportsAddReactions;
use Laravel\Converse\Contracts\Drivers\SupportsCreateInlineResponses;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteMessages;
use Laravel\Converse\Contracts\Drivers\SupportsDownloadAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsEditMessages;
use Laravel\Converse\Contracts\Drivers\SupportsFindChannels;
use Laravel\Converse\Contracts\Drivers\SupportsFindUsers;
use Laravel\Converse\Contracts\Drivers\SupportsGetChannels;
use Laravel\Converse\Contracts\Drivers\SupportsGetUsers;
use Laravel\Converse\Contracts\Drivers\SupportsListMessages;
use Laravel\Converse\Contracts\Drivers\SupportsOpenDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsRemoveReactions;
use Laravel\Converse\Contracts\Drivers\SupportsSendAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsSendEphemeralMessages;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateStatuses;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Drivers\Slack\Concerns\CallsSlackApi;
use Laravel\Converse\Drivers\Slack\Concerns\ParsesSlackEvents;
use Laravel\Converse\Drivers\Slack\Concerns\ResolvesSlackDirectory;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;
use Symfony\Component\HttpFoundation\Response;

class SlackDriver extends Driver implements IssuesWebhookSecrets, SupportsAddReactions, SupportsCreateInlineResponses, SupportsDeleteMessages, SupportsDownloadAttachments, SupportsEditMessages, SupportsFindChannels, SupportsFindUsers, SupportsGetChannels, SupportsGetUsers, SupportsListMessages, SupportsOpenDirectMessages, SupportsRemoveReactions, SupportsSendAttachments, SupportsSendEphemeralMessages, SupportsUpdateStatuses
{
    use CallsSlackApi;
    use ParsesSlackEvents;
    use ResolvesSlackDirectory;

    /** @var array<int, string> */
    protected const array FILE_HOSTS = ['files.slack.com', 'enterprise.slack.com', '*.enterprise.slack.com'];

    /** @var array<int, string> */
    protected const array UPLOAD_HOSTS = ['files.slack.com', '*.slack.com'];

    public function verify(Request $request): bool
    {
        $timestamp = (string) $request->header('X-Slack-Request-Timestamp');
        $secret = $this->token('webhook_secret');

        if ($secret === '' || $timestamp === '' || abs(time() - (int) $timestamp) > 300) {
            return false;
        }

        $signature = 'v0='.hash_hmac(
            'sha256',
            "v0:{$timestamp}:{$request->getContent()}",
            $secret,
        );

        return hash_equals($signature, (string) $request->header('X-Slack-Signature'));
    }

    public function webhookSecretHint(): string
    {
        return 'Slack issues its own signing secret. Copy it from your Slack application under Basic Information.';
    }

    public function createInlineResponse(Request $request): ?Response
    {
        $body = $request->isJson() ? $request->json() : $request->request;

        if ($body->get('type') === 'url_verification') {
            return response()->json(['challenge' => $body->get('challenge')]);
        }

        return null;
    }

    public function downloadAttachment(Attachment $attachment, int $maxBytes, int $timeout): string
    {
        $url = (string) $attachment->url();

        $downloader = $this->downloader();

        if (! $downloader->trusted($url, static::FILE_HOSTS)) {
            throw new AttachmentException('Refusing to download a Slack attachment from an untrusted host.');
        }

        $response = $downloader->request($url, ['Authorization' => 'Bearer '.$this->token('bot_token')], $maxBytes, $timeout);

        if (Str::contains(Str::lower((string) $response->header('Content-Type')), 'text/html')) {
            throw new AttachmentException('Slack returned a sign-in page instead of file bytes. Add the [files:read] scope and reinstall the app.');
        }

        return $downloader->read($response, $maxBytes);
    }

    protected function downloader(): AttachmentDownloader
    {
        return Container::getInstance()->make(AttachmentDownloader::class);
    }

    public function sendAttachment(Thread $thread, Attachment $attachment, Card|Markdown|string|null $caption = null): SentMessage
    {
        $contents = $attachment->contents();
        $name = $attachment->label();

        $upload = $this->api('files.getUploadURLExternal', [
            'filename' => $name,
            'length' => strlen($contents),
        ], asForm: true);

        $uploadUrl = (string) ($upload['upload_url'] ?? '');

        if (! $this->downloader()->trusted($uploadUrl, static::UPLOAD_HOSTS)) {
            throw new AttachmentException('Slack returned an untrusted attachment upload URL.');
        }

        Http::setHandler($this->handler())
            ->timeout((int) config('converse.attachments.timeout'))
            ->attach('file', $contents, $name)
            ->post($uploadUrl)
            ->throw();

        $result = $this->api('files.completeUploadExternal', Arr::whereNotNull([
            'files' => [['id' => (string) ($upload['file_id'] ?? ''), 'title' => $name]],
            'channel_id' => $thread->channel()->id(),
            'thread_ts' => $thread->id(),
            'initial_comment' => $caption === null ? null : $this->caption($caption),
        ]));

        return new SentMessage($thread, $this->sharedTimestamp($result, $thread), $result);
    }

    protected function caption(Card|Markdown|string $caption): string
    {
        return match (true) {
            $caption instanceof Card => BlockKitRenderer::escape($caption->fallbackText()),
            $caption instanceof Markdown => $caption->content(),
            default => BlockKitRenderer::escape($caption),
        };
    }

    /**
     * @param  array<string, mixed>  $result
     */
    protected function sharedTimestamp(array $result, Thread $thread): string
    {
        $shares = (array) data_get($result, 'files.0.shares', []);

        $timestamp = (string) (data_get($shares, "public.{$thread->channel()->id()}.0.ts")
            ?? data_get($shares, "private.{$thread->channel()->id()}.0.ts")
            ?? '');

        return $timestamp !== '' ? $timestamp : (string) data_get($result, 'files.0.id', '');
    }

    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        $result = $this->api('chat.postMessage', array_replace($this->payload($thread, $content), Arr::whereNotNull([
            'thread_ts' => $thread->id(),
        ])));

        return new SentMessage($thread, (string) ($result['ts'] ?? ''), $result);
    }

    public function openDirectMessage(string $recipient): Thread
    {
        $result = $this->api('conversations.open', ['users' => $recipient]);
        $channel = (string) data_get($result, 'channel.id', '');

        if ($channel === '') {
            throw new DriverException('Unable to resolve a Slack direct message channel.');
        }

        return new Thread($this->connection(), $channel, directMessage: true);
    }

    public function sendEphemeralMessage(Thread $thread, Card|Markdown|string $content, User $to): SentMessage
    {
        $result = $this->api('chat.postEphemeral', array_replace($this->payload($thread, $content), Arr::whereNotNull([
            'thread_ts' => $thread->id(),
            'user' => $to->id(),
        ])));

        return new SentMessage($thread, (string) ($result['message_ts'] ?? ''), $result);
    }

    public function editMessage(Thread $thread, string $messageId, Card|Markdown|string $content): SentMessage
    {
        $payload = $this->payload($thread, $content);

        if ($content instanceof Markdown) {
            $payload = [
                'channel' => $payload['channel'],
                'text' => BlockKitRenderer::escape($content->content()),
                'blocks' => [['type' => 'markdown', 'text' => $content->content()]],
            ];
        }

        $result = $this->api('chat.update', array_replace($payload, ['ts' => $messageId]));

        return new SentMessage($thread, $messageId, $result);
    }

    public function deleteMessage(Thread $thread, string $messageId): void
    {
        $this->api('chat.delete', [
            'channel' => $thread->channel()->id(),
            'ts' => $messageId,
        ]);
    }

    public function updateStatus(Thread $thread, ThreadStatus|string|null $status = null): void
    {
        if ($thread->id() === null) {
            return;
        }

        $status ??= ThreadStatus::Thinking;

        $this->api('assistant.threads.setStatus', [
            'channel_id' => $thread->channel()->id(),
            'thread_ts' => $thread->id(),
            'status' => $status instanceof ThreadStatus ? $status->value : $status,
        ]);
    }

    public function addReaction(Thread $thread, string $messageId, Emoji|string $emoji): void
    {
        $this->react('reactions.add', $thread, $messageId, $emoji);
    }

    public function removeReaction(Thread $thread, string $messageId, Emoji|string $emoji): void
    {
        $this->react('reactions.remove', $thread, $messageId, $emoji);
    }

    protected function react(string $method, Thread $thread, string $messageId, Emoji|string $emoji): void
    {
        $this->api($method, [
            'channel' => $thread->channel()->id(),
            'timestamp' => $messageId,
            'name' => Emoji::shortcode($emoji),
        ]);
    }

    /**
     * @return iterable<int, Message>
     */
    public function listMessages(Thread $thread, ?int $limit = null, ?string $cursor = null): iterable
    {
        $limit = $limit === null ? static::MAX_MESSAGES : max(1, min($limit, static::MAX_MESSAGES));

        if ($thread->id() === null) {
            return LazyCollection::make(fn (): Generator => $this->historyPages($thread, $cursor, $limit));
        }

        return LazyCollection::make(fn (): Generator => $this->reversedTail(
            $this->historyPages($thread, $cursor, static::MAX_MESSAGES),
            $limit,
        ));
    }

    /**
     * @return Generator<int, Message>
     */
    protected function historyPages(Thread $thread, ?string $latest, int $limit): Generator
    {
        $messages = $this->paginate($thread->id() !== null ? 'conversations.replies' : 'conversations.history', [
            'channel' => $thread->channel()->id(),
            'ts' => $thread->id(),
            'latest' => $latest,
        ], 'messages', $limit);

        foreach ($messages as $message) {
            yield $this->normalizeMessage($message, $thread);
        }
    }

    /**
     * @param  Generator<int, Message>  $messages
     * @return Generator<int, Message>
     */
    protected function reversedTail(Generator $messages, int $limit): Generator
    {
        $tail = [];

        foreach ($messages as $message) {
            $tail[] = $message;

            if (count($tail) > $limit) {
                array_shift($tail);
            }
        }

        yield from array_reverse($tail);
    }

    public function mention(User|string $user): Markdown
    {
        return Markdown::make('<@'.$this->userId($user).'>');
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(Thread $thread, Card|Markdown|string $content): array
    {
        $payload = match (true) {
            $content instanceof Card => $this->forThread($thread, fn (): array => BlockKitRenderer::render($content)),
            $content instanceof Markdown => ['markdown_text' => $content->content()],
            default => ['text' => BlockKitRenderer::escape($content)],
        };
        unset($payload['channel'], $payload['thread_ts'], $payload['user'], $payload['ts']);

        return array_replace($payload, ['channel' => $thread->channel()->id()]);
    }
}
