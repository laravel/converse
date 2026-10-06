<?php

declare(strict_types=1);

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Drivers\Telegram\TelegramDriver;
use Laravel\Converse\Exceptions\BotNotRegisteredException;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

it('allows bots without connections to run on the terminal alone', function (): void {
    $bot = Converse::bot('terminal-only');

    expect($bot->getConnections()->all())->toBeEmpty()
        ->and($bot->connectionsWithTerminal()->all())->toBe(['terminal']);
});

it('strictly looks up registered bots without declaring missing bots', function (): void {
    $registrar = app(BotRegistrar::class);

    expect(fn () => $registrar->get('missing'))
        ->toThrow(BotNotRegisteredException::class, 'Bot [missing] is not registered.')
        ->and($registrar->has('missing'))->toBeFalse();
});

it('binds bots to connections given as a string or an array', function (): void {
    expect(Converse::bot('by-string')->connection('slack')->getConnections()->all())->toBe(['slack'])
        ->and(Converse::bot('by-array')->connection(['slack', 'telegram'])->getConnections()->all())->toBe(['slack', 'telegram']);
});

it('binds bots to connections through the connections alias', function (): void {
    expect(Converse::bot('by-alias')->connections(['slack', 'telegram'])->getConnections()->all())->toBe(['slack', 'telegram']);
});

it('overrides the configured debounce per bot', function (): void {
    expect(Converse::bot('default')->debounceSeconds())->toBe(0)
        ->and(Converse::bot('overridden')->debounce(2)->debounceSeconds())->toBe(2);
});

it('coerces a configured debounce that arrives from the environment as a string', function (): void {
    config()->set('converse.processing.debounce', '2');

    expect(Converse::bot('configured')->debounceSeconds())->toBe(2);
});

it('requires a non-negative debounce', function (): void {
    Converse::bot('invalid')->debounce(-1);
})->throws(InvalidBotException::class, 'Debounce [-1] must be a non-negative integer');

it('binds bots to multiple connections, ignoring repeats', function (): void {
    $bot = Converse::bot('everywhere')->connection(['slack', 'telegram'])->connection('slack');

    expect($bot->getConnections()->all())->toBe(['slack', 'telegram'])
        ->and(Converse::connection('telegram', 'everywhere'))->toBeInstanceOf(TelegramDriver::class);
});

it('rejects connections the bot is not bound to', function (): void {
    Converse::bot('slack-only')->connection('slack');

    Converse::connection('telegram', 'slack-only');
})->throws(InvalidBotException::class, 'not bound to the [telegram] connection');

it('does not declare unknown bots while resolving their connections', function (): void {
    $registrar = app(BotRegistrar::class);

    expect(fn () => $registrar->connection('telegram', 'missing'))
        ->toThrow(BotNotRegisteredException::class, 'Bot [missing] is not registered.')
        ->and($registrar->has('missing'))->toBeFalse();
});

it('requires incoming events to use a connection bound to a registered bot', function (): void {
    Converse::bot('slack-only')->connection('slack');

    Converse::incoming('slack-only', Message::make(
        thread: new Thread('telegram', 'C1'),
        text: 'hi',
        user: new User('U1'),
        sentAt: new DateTimeImmutable,
    ));
})->throws(InvalidBotException::class, 'not bound to the [telegram] connection');

it('does not declare unknown bots receiving incoming events', function (): void {
    $registrar = app(BotRegistrar::class);

    expect(fn () => Converse::incoming('missing', Message::make(
        thread: new Thread('telegram', 'C1'),
        text: 'hi',
        user: new User('U1'),
        sentAt: new DateTimeImmutable,
    )))->toThrow(BotNotRegisteredException::class, 'Bot [missing] is not registered.')
        ->and($registrar->has('missing'))->toBeFalse();
});

it('opens channels and threads from a bot bound to the connection', function (): void {
    $bot = Converse::bot('support')->connection('slack');

    $channel = $bot->thread('slack', 'C123');
    $thread = $bot->thread('slack', 'C123', '1700000000.000100');

    expect($channel->forChannel()->channel()->id())->toBe('C123')
        ->and($thread->id())->toBe('1700000000.000100')
        ->and($thread->connection())->toBe('slack');
});

it('refuses to open a channel on a connection the bot is not bound to', function (): void {
    Converse::bot('slack-only')->connection('slack')->thread('telegram', 'C123');
})->throws(InvalidBotException::class, 'not bound to the [telegram] connection');

it('validates bot bindings in registrar conversation factories', function (): void {
    Converse::bot('slack-only')->connection('slack');

    expect(fn (): SentMessage => new Thread('telegram', 'C123', bot: 'slack-only')->send('hi'))
        ->toThrow(InvalidBotException::class, 'not bound to the [telegram] connection')
        ->and(fn (): SentMessage => new Thread('telegram', 'C123', bot: 'missing')->send('hi'))
        ->toThrow(BotNotRegisteredException::class, 'Bot [missing] is not registered');
});
