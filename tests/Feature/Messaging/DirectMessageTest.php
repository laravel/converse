<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Exceptions\UnsupportedCapabilityException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

it('opens a direct message thread for a platform user', function (): void {
    $fake = Converse::fake();

    $thread = Converse::directMessage('telegram', new User('12345', name: 'Jane'));

    expect($thread->connection())->toBe('telegram')
        ->and($thread->isDirectMessage())->toBeTrue()
        ->and($thread->user()?->id())->toBe('12345')
        ->and($thread->user()?->name())->toBe('Jane');

    $fake->assertNothingSent();

    $thread->send('Hello Jane');

    $fake->assertDirectMessageSent('telegram', '12345', 'Hello Jane');
});

it('creates a user for string recipients', function (): void {
    Converse::fake();

    $thread = Converse::directMessage('telegram', '12345');

    expect($thread->user()?->id())->toBe('12345');
});

it('marks inbound direct message threads as direct', function (): void {
    Converse::fake();
    DirectMessageHandler::$callback = function (Message $message): void {
        expect($message->thread()->isDirectMessage())->toBeTrue();
    };

    Converse::bot('support', DirectMessageHandler::class)
        ->connection('telegram');

    Converse::incoming('support', new Message(
        new Thread('telegram', '12345'),
        'hello',
        new User('12345'),
        new DateTimeImmutable,
        isDirectMessage: true,
    ));
});

it('rejects direct messages on unsupported connections', function (): void {
    config()->set('converse.connections.unsupported', ['driver' => 'unsupported']);

    Converse::extend('unsupported', fn ($app, array $config): UnsupportedDirectMessageDriver => new UnsupportedDirectMessageDriver($config));

    Converse::directMessage('unsupported', 'user-1');
})->throws(UnsupportedCapabilityException::class, 'The [unsupported] connection does not support direct messages.');

it('rejects direct messages on connections not bound to the bot', function (): void {
    Converse::fake();
    Converse::bot('support')->connection('slack');

    Converse::directMessage('telegram', '12345', 'support');
})->throws(InvalidBotException::class, 'Bot [support] is not bound to the [telegram] connection.');

class UnsupportedDirectMessageDriver extends Driver
{
    public function verify(Request $request): bool
    {
        return true;
    }

    public function events(array $payload): iterable
    {
        return [];
    }

    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        return new SentMessage($thread, '1');
    }
}
