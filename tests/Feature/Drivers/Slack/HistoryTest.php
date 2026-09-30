<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\LazyCollection;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\Drivers\SupportsListMessages;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;

beforeEach(function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    config()->set('converse.connections.slack.webhook_secret', 'secret');

    $this->driver = Converse::connection('slack');
});

it('fetches thread history from conversations.replies', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'messages' => [
        ['ts' => '1700.0', 'user' => 'U123', 'text' => 'question'],
        ['ts' => '1700.1', 'bot_id' => 'B1', 'text' => 'answer'],
    ]])]);

    $messages = iterator_to_array($this->driver->listMessages(new Thread('slack', 'C123', '1700.0')));

    expect($messages)->toHaveCount(2)
        ->and($messages[0]->text())->toBe('answer')
        ->and($messages[0]->user()->isBot())->toBeTrue()
        ->and($messages[1]->text())->toBe('question')
        ->and($messages[1]->id())->toBe('1700.0')
        ->and($messages[1]->sentAt()->getTimestamp())->toBe(1700);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'conversations.replies')
        && $request->header('Content-Type')[0] === 'application/x-www-form-urlencoded'
        && $request->data() === ['channel' => 'C123', 'ts' => '1700.0', 'limit' => 200]);
});

it('recognizes current bot history before callbacks with one identity lookup', function (): void {
    Http::fake([
        'slack.com/api/conversations.replies' => Http::response(['ok' => true, 'messages' => [
            ['ts' => '1700.0', 'user' => 'UBOT', 'text' => 'by user identity'],
            ['ts' => '1700.1', 'bot_id' => 'BSELF', 'text' => 'by bot identity'],
            ['ts' => '1700.2', 'bot_id' => 'BOTHER', 'text' => 'other bot'],
        ]]),
        'slack.com/api/auth.test' => Http::response([
            'ok' => true,
            'user_id' => 'UBOT',
            'bot_id' => 'BSELF',
        ]),
    ]);

    $messages = iterator_to_array($this->driver->listMessages(new Thread('slack', 'C123', '1700.0')));

    expect($messages[2]->user()->isSelf())->toBeTrue()
        ->and($messages[1]->user()->isSelf())->toBeTrue()
        ->and($messages[0]->user()->isSelf())->toBeFalse();

    Http::assertSentCount(2);
});

it('keeps callback authorization authoritative after history identity resolution', function (): void {
    Http::fake([
        'slack.com/api/conversations.replies' => Http::response(['ok' => true, 'messages' => [
            ['ts' => '1700.0', 'user' => 'USTALE', 'text' => 'old identity'],
        ]]),
        'slack.com/api/auth.test' => Http::response(['ok' => true, 'user_id' => 'USTALE', 'bot_id' => 'BSELF']),
    ]);

    iterator_to_array($this->driver->listMessages(new Thread('slack', 'C123', '1700.0')));
    $payload = payload('slack/channel_message');
    $payload['authorizations'][0]['user_id'] = 'UCURRENT';
    $payload['event']['user'] = 'USTALE';
    [$external] = iterator_to_array($this->driver->events($payload));
    $payload['event']['user'] = 'UCURRENT';
    [$current] = iterator_to_array($this->driver->events($payload));

    expect($external->user()->isSelf())->toBeFalse()
        ->and($current->user()->isSelf())->toBeTrue();

    Http::assertSentCount(2);
});

it('paginates Slack channel history with the response cursor', function (): void {
    Http::fake(function ($request) {
        if (($request->data()['cursor'] ?? null) === 'next-page') {
            return Http::response(['ok' => true, 'messages' => [
                ['ts' => '1700.0', 'user' => 'U1', 'text' => 'oldest'],
            ]]);
        }

        return Http::response([
            'ok' => true,
            'messages' => [['ts' => '1700.1', 'user' => 'U2', 'text' => 'newest']],
            'response_metadata' => ['next_cursor' => 'next-page'],
        ]);
    });

    $messages = iterator_to_array($this->driver->listMessages(new Thread('slack', 'C123')));

    expect(array_map(fn (Message $message): string => $message->text(), $messages))->toBe(['newest', 'oldest']);

    Http::assertSentCount(3);
});

it('stops paginating Slack channel history once the reader has enough messages', function (): void {
    $page = 0;

    Http::fake([
        'slack.com/api/auth.test' => Http::response(['ok' => true, 'user_id' => 'UBOT', 'bot_id' => 'BSELF']),
        'slack.com/api/conversations.history' => function () use (&$page) {
            $page++;

            return Http::response([
                'ok' => true,
                'messages' => [['ts' => "1700.{$page}", 'user' => 'U1', 'text' => "page {$page}"]],
                'response_metadata' => ['next_cursor' => $page < 25 ? "cursor-{$page}" : ''],
            ]);
        },
    ]);

    bindConnection($this->driver, 'slack');
    $thread = new Thread('slack', 'C123');

    $read = LazyCollection::make($thread->messages())->take(1)->map(fn (Message $message): string => $message->text())->all();

    expect($read)->toBe(['page 1'])
        ->and($page)->toBe(1);
});

it('stops paginating Slack thread history at the message ceiling', function (): void {
    $page = 0;

    Http::fake([
        'slack.com/api/auth.test' => Http::response(['ok' => true, 'user_id' => 'UBOT', 'bot_id' => 'BSELF']),
        'slack.com/api/conversations.replies' => function ($request) use (&$page) {
            $page++;
            $limit = (int) $request->data()['limit'];

            return Http::response([
                'ok' => true,
                'messages' => array_map(
                    fn (int $index): array => ['ts' => "170{$page}.{$index}", 'user' => 'U1', 'text' => "message {$index}"],
                    range(1, $limit),
                ),
                'response_metadata' => ['next_cursor' => "cursor-{$page}"],
            ]);
        },
    ]);

    $messages = iterator_to_array($this->driver->listMessages(new Thread('slack', 'C123', '1700.0')));

    expect($messages)->toHaveCount(SupportsListMessages::MAX_MESSAGES)
        ->and($page)->toBe(3);

    Http::assertSent(fn ($request): bool => ($request->data()['limit'] ?? null) === 100);
});

it('remembers a Slack profile lookup that resolved nothing', function (): void {
    Http::fake(['slack.com/api/users.info' => Http::response(['ok' => false, 'error' => 'user_not_found'], 200)]);

    $thread = new Thread('slack', 'C123');

    expect($thread->getUser('U404'))->toBeNull()
        ->and($thread->getUser('U404'))->toBeNull();

    Http::assertSentCount(1);
});

it('asks Slack for channel messages older than a cursor in one request', function (): void {
    Http::fake([
        'slack.com/api/auth.test' => Http::response(['ok' => true, 'user_id' => 'UBOT', 'bot_id' => 'BSELF']),
        'slack.com/api/conversations.history' => Http::response(['ok' => true, 'messages' => [
            ['ts' => '1700.4', 'user' => 'U1', 'text' => 'fourth'],
            ['ts' => '1700.3', 'user' => 'U1', 'text' => 'third'],
        ]]),
    ]);

    $messages = iterator_to_array($this->driver->listMessages(new Thread('slack', 'C123'), 2, '1700.5'));

    expect(array_map(fn (Message $message): string => $message->text(), $messages))->toBe(['fourth', 'third']);

    Http::assertSentCount(2);
    Http::assertSent(fn ($request): bool => $request->data() === [
        'channel' => 'C123',
        'latest' => '1700.5',
        'limit' => 2,
    ]);
});

it('bounds a thread read to the newest messages when Slack pages against the grain', function (): void {
    $page = 0;

    Http::fake([
        'slack.com/api/auth.test' => Http::response(['ok' => true, 'user_id' => 'UBOT', 'bot_id' => 'BSELF']),
        'slack.com/api/conversations.replies' => function ($request) use (&$page) {
            $page++;

            return Http::response([
                'ok' => true,
                'messages' => array_map(
                    fn (int $index): array => ['ts' => "1700.{$page}{$index}", 'user' => 'U1', 'text' => "page {$page} message {$index}"],
                    range(1, (int) $request->data()['limit']),
                ),
                'response_metadata' => ['next_cursor' => "cursor-{$page}"],
            ]);
        },
    ]);

    $messages = iterator_to_array($this->driver->listMessages(new Thread('slack', 'C123', '1700.0'), 3, '1700.999'));

    expect(array_map(fn (Message $message): string => $message->text(), $messages))->toBe([
        'page 3 message 100',
        'page 3 message 99',
        'page 3 message 98',
    ])->and($page)->toBe(3);

    Http::assertSent(fn ($request): bool => ($request->data()['latest'] ?? null) === '1700.999');
});

it('stops paginating when the history repeats a cursor', function (): void {
    Http::fake(['slack.com/*' => Http::response([
        'ok' => true,
        'messages' => [],
        'response_metadata' => ['next_cursor' => 'stuck'],
    ])]);

    expect(iterator_to_array($this->driver->listMessages(new Thread('slack', 'C123'))))->toBeEmpty();

    Http::assertSentCount(2);
});
