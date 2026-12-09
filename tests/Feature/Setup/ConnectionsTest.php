<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Drivers\Driver as BaseDriver;
use Laravel\Converse\Drivers\Github\GithubDriver;
use Laravel\Converse\Drivers\Slack\SlackDriver;
use Laravel\Converse\Drivers\Teams\TeamsDriver;
use Laravel\Converse\Drivers\Telegram\TelegramDriver;
use Laravel\Converse\Drivers\WhatsApp\WhatsAppDriver;
use Laravel\Converse\Exceptions\InvalidConnectionException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;

it('resolves each built-in connection from the manager by name', function (): void {
    expect(Converse::connection('slack'))->toBeInstanceOf(SlackDriver::class)
        ->and(Converse::connection('telegram'))->toBeInstanceOf(TelegramDriver::class)
        ->and(Converse::connection('github'))->toBeInstanceOf(GithubDriver::class)
        ->and(Converse::connection('teams'))->toBeInstanceOf(TeamsDriver::class)
        ->and(Converse::connection('whatsapp'))->toBeInstanceOf(WhatsAppDriver::class)
        ->and(Converse::connection('slack')->connection())->toBe('slack');
});

it('supports multiple connections for the same driver', function (): void {
    config()->set('converse.connections.slack-hr', ['driver' => 'slack', 'bot_token' => 'xoxb-hr']);

    $connection = Converse::connection('slack-hr');

    expect($connection)->toBeInstanceOf(SlackDriver::class)
        ->and($connection->connection())->toBe('slack-hr');
});

it('throws for undefined connections', function (): void {
    Converse::connection('nope');
})->throws(InvalidConnectionException::class, 'not defined');

it('supports Socialite-style custom drivers', function (): void {
    config()->set('converse.connections.matrix', ['driver' => 'matrix']);

    Converse::extend('matrix', fn ($app, array $config): FakeMatrixDriver => new FakeMatrixDriver($config));

    expect(Converse::connection('matrix'))->toBeInstanceOf(FakeMatrixDriver::class);
});

it('reports the platform behind each connection', function (): void {
    config()->set('converse.connections.slack-hr', ['driver' => 'slack', 'bot_token' => 'xoxb-hr']);
    config()->set('converse.connections.matrix', ['driver' => 'matrix']);

    Converse::extend('matrix', fn ($app, array $config): FakeMatrixDriver => new FakeMatrixDriver($config));

    expect(Converse::connection('slack')->platform())->toBe('slack')
        ->and(Converse::connection('slack-hr')->platform())->toBe('slack')
        ->and(Converse::connection('matrix')->platform())->toBe('matrix');
});

it('has no default connection to get or set', function (): void {
    app(ConverseManager::class)->getDefaultInstance();
})->throws(InvalidConnectionException::class, 'Converse does not support a default connection. Request one by name.');

it('refuses to set a default connection', function (): void {
    app(ConverseManager::class)->setDefaultInstance('slack');
})->throws(InvalidConnectionException::class, 'Converse does not support a default connection.');

class FakeMatrixDriver extends BaseDriver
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

    public function edit(SentMessage $message, Card|Markdown|string $content): SentMessage
    {
        return $message;
    }
}
