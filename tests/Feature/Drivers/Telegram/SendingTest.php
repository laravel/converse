<?php

declare(strict_types=1);

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    config()->set('converse.connections.telegram.bot_token', 'test-token');
    config()->set('converse.connections.telegram.bot_username', 'converse_bot');

    $this->driver = Converse::connection('telegram');
});

it('sends plain strings without a Telegram parse mode', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

    $thread = new Thread('telegram', '12345');

    $sent = $this->driver->sendMessage($thread, 'Hello there.');

    expect($sent->id())->toBe('7');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'bottest-token/sendMessage')
        && $request['chat_id'] === '12345'
        && $request['text'] === 'Hello there.'
        && ! isset($request['parse_mode']));
});

it('opens a direct message thread without making an api request', function (): void {
    Http::fake();

    $thread = Converse::directMessage('telegram', '12345');

    expect($thread->channel()->id())->toBe('12345')
        ->and($thread->id())->toBeNull()
        ->and($thread->isDirectMessage())->toBeTrue();

    Http::assertNothingSent();
});

it('types a driver opened direct message thread as a direct message', function (): void {
    Http::fake();

    expect($this->driver->openDirectMessage('12345')->isDirectMessage())->toBeTrue();

    Http::assertNothingSent();
});

it('does not retry unrelated Telegram API errors as plain text', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response([
        'ok' => false,
        'description' => 'Too Many Requests: retry after 5',
    ], 429)]);

    expect(fn () => $this->driver->sendMessage(new Thread('telegram', '12345'), Card::make('Busy')))
        ->toThrow(DriverRequestException::class);

    Http::assertSentCount(1);
});

it('falls back to plain text when Telegram rejects formatted content', function (): void {
    Http::fake([
        'api.telegram.org/*' => Http::sequence()
            ->push(['ok' => false, 'description' => "Bad Request: can't parse entities"], 400)
            ->push(['ok' => true, 'result' => ['message_id' => 8]]),
    ]);

    $sent = $this->driver->sendMessage(new Thread('telegram', '12345'), Markdown::make('broken **markdown**'));

    expect($sent->id())->toBe('8');

    Http::assertSent(fn ($request): bool => $request['text'] === 'broken *markdown*'
        && $request['parse_mode'] === 'MarkdownV2');
    Http::assertSent(fn ($request): bool => $request['text'] === 'broken **markdown**'
        && ! isset($request['parse_mode']));
});

it('sends a mention as a MarkdownV2 inline link', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 10]])]);

    $this->driver->sendMessage(new Thread('telegram', '12345'), Markdown::make('Reviewed by '.$this->driver->mention(new User('2', 'Jane [Doe]'))));

    Http::assertSent(fn ($request): bool => $request['text'] === 'Reviewed by [Jane Doe](tg://user?id=2)'
        && $request['parse_mode'] === 'MarkdownV2');
});

it('renders cards as inline keyboards', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]])]);

    $this->driver->sendMessage(
        new Thread('telegram', '12345'),
        Card::make('Hi')->withChildren(Actions::make(Button::make('go')->withLabel('Go'))),
    );

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendRichMessage')
        && isset($request['reply_markup']['inline_keyboard'])
        && isset($request['rich_message']['html']));
});

it('falls back to regular Telegram cards when rich messages are unavailable', function (): void {
    Http::fake([
        'api.telegram.org/*' => Http::sequence()
            ->push(['ok' => false, 'description' => 'Bad Request: method not found'], 400)
            ->push(['ok' => true, 'result' => ['message_id' => 9]]),
    ]);

    $sent = $this->driver->sendMessage(
        new Thread('telegram', '12345'),
        Card::make('Hi')->withChildren(Actions::make(Button::make('go')->withLabel('Go'))),
    );

    expect($sent->id())->toBe('9');

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendRichMessage'));
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
        && $request['text'] === '<b>Hi</b>'
        && $request['parse_mode'] === 'HTML'
        && isset($request['reply_markup']['inline_keyboard']));
});

it('edits Telegram cards as rich messages', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]])]);
    $message = new SentMessage(new Thread('telegram', '12345'), '9');

    $this->driver->editMessage($message->thread(), $message->id(), Card::make('Resolved'));

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/editMessageText')
        && $request['rich_message']['html'] === '<h1>Resolved</h1>'
        && $request['message_id'] === 9);
});

it('escapes dynamic Telegram card content', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 10]])]);

    $this->driver->sendMessage(
        new Thread('telegram', '12345'),
        Card::make('R&D <review>')->withChildren(Fields::make(Field::make('Owner', 'Jane & John'))),
    );

    Http::assertSent(fn ($request): bool => $request['rich_message']['html'] === '<h1>R&amp;D &lt;review&gt;</h1><table bordered><tr><th>Owner</th><td>Jane &amp; John</td></tr></table>');
});

it('falls back from Telegram card HTML without exposing tags', function (): void {
    Http::fake([
        'api.telegram.org/*' => Http::sequence()
            ->push(['ok' => false, 'description' => "Bad Request: can't parse entities"], 400)
            ->push(['ok' => false, 'description' => "Bad Request: can't parse entities"], 400)
            ->push(['ok' => true, 'result' => ['message_id' => 11]]),
    ]);

    $this->driver->sendMessage(new Thread('telegram', '12345'), Card::make('Review')->withChildren(Text::make('**Important**')));

    Http::assertSent(fn ($request): bool => isset($request['text'])
        && $request['text'] === "Review\n\nImportant"
        && ! isset($request['parse_mode']));
});

it('does not let raw Telegram cards override transport routing', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 12]])]);
    $card = Card::make('Safe')->withRaw('telegram', [
        'text' => 'Safe',
        'chat_id' => 'other',
        'message_thread_id' => 99,
    ]);

    $this->driver->sendMessage(new Thread('telegram', '12345'), $card);

    Http::assertSent(fn ($request): bool => $request['chat_id'] === '12345'
        && ! isset($request['message_thread_id']));
});

it('reacts with unicode emoji', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);

    $this->driver->addReaction(new Thread('telegram', '99'), '5', Emoji::ThumbsUp);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'setMessageReaction')
        && $request['reaction'] === [['type' => 'emoji', 'emoji' => '👍']]);
});

it('deletes messages and removes Telegram reactions', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);
    $message = new SentMessage(new Thread('telegram', '99'), '5');

    $this->driver->deleteMessage($message->thread(), $message->id());
    $this->driver->removeReaction($message->thread(), $message->id(), Emoji::ThumbsUp);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'deleteMessage')
        && $request['chat_id'] === '99'
        && $request['message_id'] === 5);
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'setMessageReaction')
        && $request['reaction'] === []);
});

it('targets the message rather than the chat for an inbound message ID', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 45]])]);
    $thread = new Thread('telegram', '-100123');

    $this->driver->editMessage($thread, '-100123:45', 'Edited.');
    $this->driver->deleteMessage($thread, '-100123:45');
    $this->driver->addReaction($thread, '-100123:45', Emoji::ThumbsUp);
    $this->driver->removeReaction($thread, '-100123:45', Emoji::ThumbsUp);

    Http::assertSentCount(4);
    Http::assertNotSent(fn ($request): bool => $request['message_id'] !== 45);
});

it('sends typing activity to the active forum topic', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);

    $this->driver->updateStatus(new Thread('telegram', '-100123', '42'));

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'sendChatAction')
        && $request['message_thread_id'] === 42);
});

it('sends no chat action when the typing status is cleared', function (): void {
    Http::fake();

    $this->driver->updateStatus(new Thread('telegram', '-100123', '42'), status: ThreadStatus::Idle);

    Http::assertNothingSent();
});

it('treats a blank thread status as cleared', function (): void {
    Http::fake();

    new Thread('telegram', '-100123', '42')->updateStatus('');

    Http::assertNothingSent();
});

it('never repeats the bot token back when the transport fails', function (Throwable $failure): void {
    Http::fake(fn (): never => throw $failure);

    try {
        Converse::connection('telegram')->sendMessage(new Thread('telegram', '999'), 'hi');
    } catch (Throwable $throwable) {
        expect($throwable->getMessage())->not->toContain('test-token')
            ->and($throwable->getMessage())->toContain('[redacted]')
            ->and($throwable->getPrevious())->toBeNull();

        return;
    }

    $this->fail('The send should have failed.');
})->with([
    'connection' => [fn (): ConnectionException => new ConnectionException('cURL error 28: Operation timed out for https://api.telegram.org/bottest-token/sendMessage')],
    'transport' => [fn (): ConnectException => new ConnectException(
        'cURL error 55: Send failure for https://api.telegram.org/bottest-token/sendMessage',
        new Request('POST', 'https://api.telegram.org/bottest-token/sendMessage'),
    )],
]);

it('edits plain text in place', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]])]);

    $this->driver->editMessage(new Thread('telegram', '12345'), '9', 'Resolved.');

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/editMessageText')
        && $request['text'] === 'Resolved.'
        && $request['message_id'] === 9
        && ! isset($request['rich_message']));
});

it('surfaces an edit Telegram refused for its own reasons', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Bad Request: message to edit not found'], 400)]);

    $this->driver->editMessage(new Thread('telegram', '12345'), '9', Card::make('Resolved'));
})->throws(DriverRequestException::class, 'message to edit not found');

it('surfaces a send Telegram refused for a reason other than markdown', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Bad Request: chat not found'], 400)]);

    $this->driver->sendMessage(new Thread('telegram', '12345'), Markdown::make('**Ship it**'));
})->throws(DriverRequestException::class, 'chat not found');

it('edits a Telegram card as plain text when rich messages are unsupported', function (): void {
    Http::fake([
        'api.telegram.org/*' => Http::sequence()
            ->push(['ok' => false, 'description' => 'Bad Request: method not found'], 400)
            ->push(['ok' => true, 'result' => ['message_id' => 9]]),
    ]);

    $this->driver->editMessage(new Thread('telegram', '12345'), '9', Card::make('Resolved'));

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/editMessageText')
        && ($request['text'] ?? null) === '<b>Resolved</b>'
        && $request['parse_mode'] === 'HTML');
});
