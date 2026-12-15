<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\WhatsApp;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Concerns\BuildsCacheKeys;
use Laravel\Converse\Contracts\Drivers\ProvidesSetup;
use Laravel\Converse\Contracts\Drivers\ReceivesWebhooks;
use Laravel\Converse\Contracts\Drivers\SupportsAddReactions;
use Laravel\Converse\Contracts\Drivers\SupportsCreateInlineResponses;
use Laravel\Converse\Contracts\Drivers\SupportsDownloadAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsOpenDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsRemoveReactions;
use Laravel\Converse\Contracts\Drivers\SupportsSendAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateStatuses;
use Laravel\Converse\Drivers\Concerns\RetriesRateLimits;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Drivers\WhatsApp\Concerns\ConfiguresWhatsAppBot;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

class WhatsAppDriver extends Driver implements ProvidesSetup, ReceivesWebhooks, SupportsAddReactions, SupportsCreateInlineResponses, SupportsDownloadAttachments, SupportsOpenDirectMessages, SupportsRemoveReactions, SupportsSendAttachments, SupportsUpdateStatuses
{
    use BuildsCacheKeys;
    use ConfiguresWhatsAppBot;
    use RetriesRateLimits;

    /** @see https://developers.facebook.com/docs/graph-api/overview#versions */
    protected const string API = 'https://graph.facebook.com/v22.0';

    protected const int INBOUND_MESSAGE_TTL = 86400;

    /** @var array<string, array{type: AttachmentType, mime: string, caption?: bool}> */
    protected const array MEDIA = [
        'image' => ['type' => AttachmentType::Image, 'mime' => 'image/jpeg', 'caption' => true],
        'audio' => ['type' => AttachmentType::Audio, 'mime' => 'audio/ogg'],
        'video' => ['type' => AttachmentType::Video, 'mime' => 'video/mp4', 'caption' => true],
        'document' => ['type' => AttachmentType::Document, 'mime' => Attachment::DEFAULT_MIME_TYPE, 'caption' => true],
        'sticker' => ['type' => AttachmentType::Image, 'mime' => 'image/webp'],
    ];

    public function verify(Request $request): bool
    {
        if ($request->isMethod('GET')) {
            $token = $this->token('verify_token');

            return $token !== ''
                && $request->query('hub_mode') === 'subscribe'
                && hash_equals($token, (string) $request->query('hub_verify_token'));
        }

        $secret = $this->token('app_secret');
        $signature = (string) $request->header('X-Hub-Signature-256');

        return $secret !== ''
            && $signature !== ''
            && hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $signature);
    }

    public function createInlineResponse(Request $request): ?SymfonyResponse
    {
        if (! $request->isMethod('GET')) {
            return null;
        }

        return response((string) $request->query('hub_challenge'), 200)
            ->header('Content-Type', 'text/plain');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Action|Command|Message|Reaction>
     */
    public function events(array $payload): iterable
    {
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            foreach ((array) ($entry['changes'] ?? []) as $change) {
                if (! is_array($change) || ($change['field'] ?? null) !== 'messages') {
                    continue;
                }

                $value = (array) ($change['value'] ?? []);

                yield from $this->messageEvents($value);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $value
     * @return iterable<int, Action|Command|Message|Reaction>
     */
    protected function messageEvents(array $value): iterable
    {
        $contacts = collect((array) ($value['contacts'] ?? []))
            ->filter(fn (mixed $contact): bool => is_array($contact))
            ->keyBy(fn (array $contact): string => (string) ($contact['wa_id'] ?? $contact['user_id'] ?? ''));

        foreach ((array) ($value['messages'] ?? []) as $message) {
            if (! is_array($message)) {
                continue;
            }

            $from = (string) ($message['from'] ?? $message['from_user_id'] ?? '');

            if ($from === '') {
                continue;
            }

            $contact = (array) ($contacts->get($from) ?? []);
            $thread = new Thread($this->connection(), $from, directMessage: true);
            $id = isset($message['id']) ? (string) $message['id'] : null;
            $user = new User(
                id: $from,
                name: isset($contact['profile']['name']) ? (string) $contact['profile']['name'] : null,
            );

            if ($id !== null) {
                $this->rememberInboundMessageId($thread, $id);
            }

            $type = (string) ($message['type'] ?? '');

            if ($type === 'reaction') {
                yield $this->reactionEvent($message, $thread, $user, $id);

                continue;
            }

            if ($type === 'interactive') {
                yield $this->actionEvent($message, $thread, $user, $id);

                continue;
            }

            if ($type === 'text') {
                $text = (string) ($message['text']['body'] ?? '');

                if ($text === '') {
                    continue;
                }

                if ($this->isCommand($text)) {
                    [$command, $arguments] = $this->splitCommand($text);

                    yield new Command(
                        thread: $thread,
                        name: Str::ltrim($command, '/'),
                        user: $user,
                        text: Str::trim($arguments),
                        eventId: $id,
                        raw: $message,
                        isDirectMessage: true,
                    );

                    continue;
                }

                yield Message::make(
                    thread: $thread,
                    text: $text,
                    user: $user,
                    sentAt: $this->sentAt($message),
                )->withDirectMessage(true)
                    ->withId($id)
                    ->withEventId($id);

                continue;
            }

            if ($type === 'location') {
                $text = $this->locationText((array) ($message['location'] ?? []));

                if ($text === '') {
                    continue;
                }

                yield Message::make(
                    thread: $thread,
                    text: $text,
                    user: $user,
                    sentAt: $this->sentAt($message),
                )->withDirectMessage(true)
                    ->withId($id)
                    ->withEventId($id);

                continue;
            }

            if ($type === 'contacts') {
                $text = $this->contactsText((array) ($message['contacts'] ?? []));

                if ($text === '') {
                    continue;
                }

                yield Message::make(
                    thread: $thread,
                    text: $text,
                    user: $user,
                    sentAt: $this->sentAt($message),
                )->withDirectMessage(true)
                    ->withId($id)
                    ->withEventId($id);

                continue;
            }

            $attachments = $this->attachments($message);

            if ($attachments->isEmpty()) {
                continue;
            }

            yield Message::make(
                thread: $thread,
                text: $this->mediaCaption($message, $type),
                user: $user,
                sentAt: $this->sentAt($message),
            )->withDirectMessage(true)
                ->withId($id)
                ->withEventId($id)
                ->withAttachments($attachments);
        }
    }

    /**
     * @param  array<string, mixed>  $location
     */
    protected function locationText(array $location): string
    {
        $latitude = $location['latitude'] ?? null;
        $longitude = $location['longitude'] ?? null;

        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            return '';
        }

        return collect([
            'Shared a location',
            isset($location['name']) ? 'name: '.$location['name'] : null,
            isset($location['address']) ? 'address: '.$location['address'] : null,
            'latitude: '.$latitude,
            'longitude: '.$longitude,
        ])->filter()->implode("\n");
    }

    /**
     * @param  array<int, mixed>  $contacts
     */
    protected function contactsText(array $contacts): string
    {
        $lines = collect($contacts)
            ->filter(fn (mixed $contact): bool => is_array($contact))
            ->map(function (array $contact): string {
                $name = (string) ($contact['name']['formatted_name'] ?? $contact['name']['first_name'] ?? 'Contact');
                $phones = collect((array) ($contact['phones'] ?? []))
                    ->filter(fn (mixed $phone): bool => is_array($phone))
                    ->map(fn (array $phone): string => (string) ($phone['phone'] ?? $phone['wa_id'] ?? ''))
                    ->filter()
                    ->implode(', ');

                return $phones === '' ? $name : "{$name}: {$phones}";
            })
            ->filter()
            ->values();

        return $lines->isEmpty() ? '' : "Shared contact(s)\n".$lines->implode("\n");
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function reactionEvent(array $message, Thread $thread, User $user, ?string $eventId): Reaction
    {
        $emoji = (string) ($message['reaction']['emoji'] ?? '');

        return new Reaction(
            thread: $thread,
            emoji: $emoji,
            user: $user,
            messageId: isset($message['reaction']['message_id']) ? (string) $message['reaction']['message_id'] : null,
            added: $emoji !== '',
            eventId: $eventId,
            raw: $message,
            isDirectMessage: true,
        );
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function actionEvent(array $message, Thread $thread, User $user, ?string $eventId): Action
    {
        $interactive = (array) ($message['interactive'] ?? []);
        $reply = (array) ($interactive['button_reply'] ?? $interactive['list_reply'] ?? []);
        $segments = explode('|', (string) ($reply['id'] ?? ''), 2);

        return new Action(
            thread: $thread,
            actionId: $segments[0] === '' ? 'whatsapp_reply' : $segments[0],
            user: $user,
            value: $segments[1] ?? null,
            messageId: $eventId,
            eventId: $eventId,
            raw: $message,
            isDirectMessage: true,
        );
    }

    /**
     * @param  array<string, mixed>  $message
     * @return Collection<int, Attachment>
     */
    protected function attachments(array $message): Collection
    {
        foreach (static::MEDIA as $key => $meta) {
            $media = $message[$key] ?? null;

            if (! is_array($media) || ($media['id'] ?? '') === '') {
                continue;
            }

            return collect([new Attachment(
                type: $meta['type'],
                mimeType: (string) ($media['mime_type'] ?? $meta['mime']),
                name: isset($media['filename']) ? (string) $media['filename'] : null,
                id: (string) $media['id'],
            )]);
        }

        return collect();
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function mediaCaption(array $message, string $type): string
    {
        $media = (array) ($message[$type] ?? []);

        return (string) ($media['caption'] ?? '');
    }

    protected function isCommand(string $text): bool
    {
        return Str::startsWith($text, '/') && strlen($this->splitCommand($text)[0]) > 1;
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function sentAt(array $message): CarbonImmutable
    {
        $timestamp = $message['timestamp'] ?? null;

        return is_numeric($timestamp)
            ? CarbonImmutable::createFromTimestampUTC((int) $timestamp)
            : CarbonImmutable::now('UTC');
    }

    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        return $this->forThread($thread, function () use ($thread, $content): SentMessage {
            $result = $this->api([
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $thread->channel()->id(),
                ...$this->messagePayload($content),
            ]);

            return new SentMessage($thread, (string) ($result['messages'][0]['id'] ?? ''), $result);
        });
    }

    /**
     * @return array<string, mixed>
     */
    protected function messagePayload(Card|Markdown|string $content): array
    {
        if ($content instanceof Card) {
            return InteractiveRenderer::render($content);
        }

        $body = $this->text($content);

        return [
            'type' => 'text',
            'text' => [
                'preview_url' => Str::contains($body, ['http://', 'https://']),
                'body' => $body,
            ],
        ];
    }

    public function sendAttachment(Thread $thread, Attachment $attachment, Card|Markdown|string|null $caption = null): SentMessage
    {
        return $this->forThread($thread, function () use ($thread, $attachment, $caption): SentMessage {
            $type = $this->attachmentType($attachment);

            $media = $this->isRemote($attachment)
                ? ['link' => (string) $attachment->url()]
                : ['id' => $this->uploadMedia($attachment)];

            if ($caption !== null && in_array($type, ['image', 'video', 'document'], true)) {
                $media['caption'] = $this->text($caption instanceof Card ? $caption->fallbackText() : $caption);
            }

            if ($type === 'document' && $attachment->label() !== '') {
                $media['filename'] = $attachment->label();
            }

            $result = $this->api([
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $thread->channel()->id(),
                'type' => $type,
                $type => $media,
            ]);

            return new SentMessage($thread, (string) ($result['messages'][0]['id'] ?? ''), $result);
        });
    }

    protected function attachmentType(Attachment $attachment): string
    {
        return match ($attachment->type()) {
            AttachmentType::Image => 'image',
            AttachmentType::Audio => 'audio',
            AttachmentType::Video => 'video',
            AttachmentType::Document => 'document',
        };
    }

    protected function isRemote(Attachment $attachment): bool
    {
        return ! $attachment->hasContents()
            && ! $attachment->isStored()
            && Str::startsWith((string) $attachment->url(), ['http://', 'https://']);
    }

    protected function uploadMedia(Attachment $attachment): string
    {
        $phoneNumberId = $this->token('phone_number_id');

        try {
            $response = Http::withToken($this->token('access_token'))
                ->timeout((int) config('converse.attachments.timeout', 30))
                ->setHandler($this->handler())
                ->retry(2, $this->rateLimitWait(...), $this->waitsOutRateLimit(...))
                ->attach('file', $attachment->contents(), $attachment->label(), ['Content-Type' => $attachment->mimeType()])
                ->post(static::API.'/'.rawurlencode($phoneNumberId).'/media', [
                    'messaging_product' => 'whatsapp',
                    'type' => $attachment->mimeType(),
                ])
                ->throw();
        } catch (RequestException $requestException) {
            throw $this->rejected($requestException);
        }

        $id = (string) $response->json('id', '');

        if ($id === '') {
            throw new AttachmentException('WhatsApp media upload did not return a media id.');
        }

        return $id;
    }

    public function downloadAttachment(Attachment $attachment, int $maxBytes, int $timeout): string
    {
        $mediaId = (string) $attachment->id();

        try {
            $meta = $this->get(static::API.'/'.rawurlencode($mediaId));
            $url = (string) ($meta['url'] ?? '');

            if ($url === '') {
                throw new AttachmentException("WhatsApp returned no download URL for the attachment [{$mediaId}].");
            }

            return $this->downloader()->fetch($url, [
                'Authorization' => 'Bearer '.$this->token('access_token'),
            ], $maxBytes, $timeout);
        } catch (AttachmentException $attachmentException) {
            throw $attachmentException;
        } catch (Throwable) {
            throw new AttachmentException("Unable to download the WhatsApp attachment [{$mediaId}].");
        }
    }

    public function addReaction(Thread $thread, string $messageId, Emoji|string $emoji): void
    {
        $this->react($thread, $messageId, $this->reactionEmoji($emoji));
    }

    public function removeReaction(Thread $thread, string $messageId, Emoji|string $emoji): void
    {
        $this->react($thread, $messageId, '');
    }

    protected function reactionEmoji(Emoji|string $emoji): string
    {
        if ($emoji instanceof Emoji) {
            return $emoji->value;
        }

        if (($parsed = Emoji::parse($emoji)) instanceof Emoji) {
            return $parsed->value;
        }

        if ($emoji !== '' && preg_match('/\p{Extended_Pictographic}/u', $emoji) === 1) {
            return $emoji;
        }

        throw new DriverException("WhatsApp reactions require a unicode emoji or a known Converse Emoji shortcode, got [{$emoji}].");
    }

    protected function react(Thread $thread, string $messageId, string $emoji): void
    {
        $this->api([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $thread->channel()->id(),
            'type' => 'reaction',
            'reaction' => [
                'message_id' => $messageId,
                'emoji' => $emoji,
            ],
        ]);
    }

    public function updateStatus(Thread $thread, ThreadStatus|string|null $status = null): void
    {
        if ($status === ThreadStatus::Idle) {
            return;
        }

        $messageId = $this->inboundMessageId($thread);

        if ($messageId === null) {
            return;
        }

        $this->api([
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $messageId,
            'typing_indicator' => [
                'type' => 'text',
            ],
        ]);
    }

    public function openDirectMessage(string $recipient): Thread
    {
        return new Thread($this->connection(), $recipient, directMessage: true);
    }

    public function mention(User|string $user): Markdown
    {
        return Markdown::make($this->userId($user));
    }

    protected function text(Card|Markdown|string $content): string
    {
        if ($content instanceof Card) {
            return MarkdownRenderer::render(collect([$content->title(), $content->subtitle()])->filter()->implode("\n"));
        }

        return MarkdownRenderer::render((string) $content);
    }

    protected function rememberInboundMessageId(Thread $thread, string $messageId): void
    {
        $this->cache()->put($this->inboundMessageCacheKey($thread), $messageId, static::INBOUND_MESSAGE_TTL);
    }

    protected function inboundMessageId(Thread $thread): ?string
    {
        $messageId = $this->cache()->get($this->inboundMessageCacheKey($thread));

        return is_string($messageId) && $messageId !== '' ? $messageId : null;
    }

    protected function inboundMessageCacheKey(Thread $thread): string
    {
        return $this->cacheKey('whatsapp-inbound', null, $this->connection(), $thread->channel()->id());
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function api(array $payload): array
    {
        $phoneNumberId = $this->token('phone_number_id');

        try {
            $response = Http::withToken($this->token('access_token'))
                ->timeout(static::API_TIMEOUT)
                ->setHandler($this->handler())
                ->retry(2, $this->rateLimitWait(...), $this->waitsOutRateLimit(...))
                ->asJson()
                ->post(static::API.'/'.rawurlencode($phoneNumberId).'/messages', $payload)
                ->throw();
        } catch (RequestException $requestException) {
            throw $this->rejected($requestException);
        }

        return (array) $response->json();
    }

    /**
     * @return array<string, mixed>
     */
    protected function get(string $url): array
    {
        try {
            $response = Http::withToken($this->token('access_token'))
                ->timeout(static::API_TIMEOUT)
                ->setHandler($this->handler())
                ->retry(2, $this->rateLimitWait(...), $this->waitsOutRateLimit(...))
                ->get($url)
                ->throw();
        } catch (RequestException $requestException) {
            throw $this->rejected($requestException);
        }

        return (array) $response->json();
    }

    protected function rejected(RequestException $requestException): DriverRequestException
    {
        $error = $requestException->response->json('error');

        return $this->requestFailed(sprintf(
            'WhatsApp API call failed with status [%d] and error [%s].',
            $requestException->response->status(),
            is_array($error) ? (string) ($error['message'] ?? 'unknown error') : 'unknown error',
        ), $requestException->response);
    }

    protected function cache(): Repository
    {
        return Cache::store(config('converse.cache.store'));
    }

    /** @see https://developers.facebook.com/docs/graph-api/overview/rate-limiting */
    protected function rateLimitDelay(Response $response): ?int
    {
        return $response->tooManyRequests() ? static::retryAfterHeader($response) ?? static::RATE_LIMIT_FALLBACK : null;
    }
}
