<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\WhatsApp;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\ProvidesSetup;
use Laravel\Converse\Contracts\Drivers\ReceivesWebhooks;
use Laravel\Converse\Contracts\Drivers\SupportsCreateInlineResponses;
use Laravel\Converse\Drivers\Concerns\RetriesRateLimits;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Drivers\WhatsApp\Concerns\ConfiguresWhatsAppBot;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class WhatsAppDriver extends Driver implements ProvidesSetup, ReceivesWebhooks, SupportsCreateInlineResponses
{
    use ConfiguresWhatsAppBot;
    use RetriesRateLimits;

    /** @see https://developers.facebook.com/docs/graph-api/overview#versions */
    protected const string API = 'https://graph.facebook.com/v22.0';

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
     * @return iterable<int, Message>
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
     * @return iterable<int, Message>
     */
    protected function messageEvents(array $value): iterable
    {
        $contacts = collect((array) ($value['contacts'] ?? []))
            ->filter(fn (mixed $contact): bool => is_array($contact))
            ->keyBy(fn (array $contact): string => (string) ($contact['wa_id'] ?? $contact['user_id'] ?? ''));

        foreach ((array) ($value['messages'] ?? []) as $message) {
            if (! is_array($message) || ($message['type'] ?? null) !== 'text') {
                continue;
            }

            $from = (string) ($message['from'] ?? $message['from_user_id'] ?? '');
            $text = (string) ($message['text']['body'] ?? '');

            if ($from === '' || $text === '') {
                continue;
            }

            $contact = (array) ($contacts->get($from) ?? []);
            $thread = new Thread($this->connection(), $from, directMessage: true);
            $id = isset($message['id']) ? (string) $message['id'] : null;

            yield Message::make(
                thread: $thread,
                text: $text,
                user: new User(
                    id: $from,
                    name: isset($contact['profile']['name']) ? (string) $contact['profile']['name'] : null,
                ),
                sentAt: $this->sentAt($message),
            )->withDirectMessage(true)
                ->withId($id)
                ->withEventId($id);
        }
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
                'type' => 'text',
                'text' => [
                    'preview_url' => false,
                    'body' => $this->text($content),
                ],
            ]);

            return new SentMessage($thread, (string) ($result['messages'][0]['id'] ?? ''), $result);
        });
    }

    public function mention(User|string $user): Markdown
    {
        return Markdown::make($this->userId($user));
    }

    protected function text(Card|Markdown|string $content): string
    {
        if ($content instanceof Card) {
            return collect([$content->title(), $content->subtitle()])->filter()->implode("\n");
        }

        return (string) $content;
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

    protected function rejected(RequestException $requestException): DriverRequestException
    {
        $error = $requestException->response->json('error');

        return $this->requestFailed(sprintf(
            'WhatsApp API call failed with status [%d] and error [%s].',
            $requestException->response->status(),
            is_array($error) ? (string) ($error['message'] ?? 'unknown error') : 'unknown error',
        ), $requestException->response);
    }

    /** @see https://developers.facebook.com/docs/graph-api/overview/rate-limiting */
    protected function rateLimitDelay(Response $response): ?int
    {
        return $response->tooManyRequests() ? static::retryAfterHeader($response) ?? static::RATE_LIMIT_FALLBACK : null;
    }
}
