<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Facades\Converse;

beforeEach(function (): void {
    config()->set('converse.connections.telegram.bot_token', 'test-token');
    config()->set('converse.connections.telegram.bot_username', 'converse_bot');

    $this->driver = Converse::connection('telegram');
});

it('normalizes a private message into a direct message event', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('telegram/message')));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->text())->toBe('Hello there')
        ->and($event->isDirectMessage())->toBeTrue()
        ->and($event->user()->name())->toBe('Jane Doe')
        ->and($event->user()->username())->toBe('janedoe')
        ->and($event->thread()->channel()->id())->toBe('12345')
        ->and($event->id())->toBe('12345:55')
        ->and($event->eventId())->toBe('100001')
        ->and($event->sentAt()->getTimestamp())->toBe(1700000000);
});

it('detects messages that mention the configured bot username', function (): void {
    $payload = payload('telegram/message');
    $payload['message']['text'] = 'Hello @converse_bot';

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->isMention())->toBeTrue();
});

it('matches Telegram mentions case-insensitively with a username boundary', function (): void {
    $payload = payload('telegram/message');
    $payload['message']['text'] = 'Hello @CONVERSE_BOT and @converse_bot-dev';

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->isMention())->toBeTrue();

    $payload['message']['text'] = 'Hello @converse_bot-dev';

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->isMention())->toBeFalse();
});

it('normalizes a bot command into a command event', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('telegram/command')));

    expect($event)->toBeInstanceOf(Command::class)
        ->and($event->command())->toBe('status')
        ->and($event->text())->toBe('production')
        ->and($event->isDirectMessage())->toBeTrue();
});

it('normalizes bot commands in media captions', function (): void {
    $payload = payload('telegram/message');
    unset($payload['message']['text']);
    $payload['message']['caption'] = '/inspect photo';
    $payload['message']['caption_entities'] = [['type' => 'bot_command', 'offset' => 0, 'length' => 8]];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Command::class)
        ->and($event->command())->toBe('inspect')
        ->and($event->text())->toBe('photo');
});

it('leaves commands addressed to another bot as messages', function (): void {
    $payload = payload('telegram/command');
    $payload['message']['text'] = '/status@other_bot production';

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->text())->toBe('/status@other_bot production');
});

it('normalizes channel posts with their sender chat', function (): void {
    $payload = payload('telegram/message');
    $payload['channel_post'] = $payload['message'];
    $payload['channel_post']['chat'] = ['id' => -100123, 'type' => 'channel', 'title' => 'News'];
    $payload['channel_post']['sender_chat'] = ['id' => -100123, 'type' => 'channel', 'title' => 'News'];
    unset($payload['message'], $payload['channel_post']['from']);

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->thread()->channel()->id())->toBe('-100123')
        ->and($event->user()->id())->toBe('-100123')
        ->and($event->user()->name())->toBe('News');
});

it('normalizes a callback query into an action and answers it', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);

    [$event] = iterator_to_array($this->driver->events(payload('telegram/callback_query')));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId())->toBe('approve-refund')
        ->and($event->value())->toBe('1042')
        ->and($event->thread()->channel()->id())->toBe('-1002001')
        ->and($event->messageId())->toBe('60')
        ->and($event->isDirectMessage())->toBeFalse();

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'answerCallbackQuery')
        && $request['callback_query_id'] === '4382bfdwdsb323b2d9');
});

it('reports a failed acknowledgement and still dispatches the callback action', function (): void {
    Exceptions::fake();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'callback query is too old'], 400)]);

    [$event] = iterator_to_array($this->driver->events(payload('telegram/callback_query')));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId())->toBe('approve-refund');

    Exceptions::assertReported(DriverRequestException::class);
});

it('normalizes edited messages', function (): void {
    iterator_to_array($this->driver->events(payload('telegram/message')));
    $payload = payload('telegram/message');
    $payload['update_id'] = 100002;
    $payload['edited_message'] = $payload['message'];
    $payload['edited_message']['text'] = 'Hello again';
    $payload['edited_message']['edit_date'] = 1700000060;
    unset($payload['message']);

    [$edited] = iterator_to_array($this->driver->events($payload));

    expect($edited->id())->toBe('12345:55')
        ->and($edited->eventId())->toBe('100002')
        ->and($edited->text())->toBe('Hello again')
        ->and($edited->isEdited())->toBeTrue()
        ->and($edited->editedAt()?->getTimestamp())->toBe(1700000060);
});

it('emits added and removed reactions from a single update', function (): void {
    $events = iterator_to_array($this->driver->events([
        'update_id' => 42,
        'message_reaction' => [
            'chat' => ['id' => 123, 'type' => 'private'],
            'message_id' => 7,
            'user' => ['id' => 55],
            'old_reaction' => [['type' => 'emoji', 'emoji' => '👍']],
            'new_reaction' => [['type' => 'emoji', 'emoji' => '🎉']],
        ],
    ]));

    expect($events)->toHaveCount(2)
        ->and($events[0]->emoji())->toBe('🎉')
        ->and($events[0]->isAdded())->toBeTrue()
        ->and($events[0]->messageId())->toBe('7')
        ->and($events[0]->isDirectMessage())->toBeTrue()
        ->and($events[0]->eventId())->not->toBe($events[1]->eventId())
        ->and($events[1]->emoji())->toBe('👍')
        ->and($events[1]->isAdded())->toBeFalse()
        ->and($events[1]->isDirectMessage())->toBeTrue();
});

it('normalizes custom reactions from an anonymous actor chat', function (): void {
    [$event] = iterator_to_array($this->driver->events([
        'update_id' => 43,
        'message_reaction' => [
            'chat' => ['id' => -100123, 'type' => 'supergroup'],
            'message_id' => 8,
            'actor_chat' => ['id' => -100456, 'type' => 'channel', 'title' => 'Moderators'],
            'old_reaction' => [],
            'new_reaction' => [['type' => 'custom_emoji', 'custom_emoji_id' => 'custom-1']],
        ],
    ]));

    expect($event->emoji())->toBe('custom_emoji:custom-1')
        ->and($event->user()->id())->toBe('-100456')
        ->and($event->user()->name())->toBe('Moderators');
});

it('normalizes a bot command separated from its arguments by a newline', function (): void {
    $payload = payload('telegram/command');
    $payload['message']['text'] = "/status@converse_bot\nproduction";

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Command::class)
        ->and($event->command())->toBe('status')
        ->and($event->text())->toBe('production');
});
