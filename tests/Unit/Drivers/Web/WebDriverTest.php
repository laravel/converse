<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Laravel\Ai\AgentUserInteraction\Chat;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\Contracts\Drivers\ReceivesWebhooks;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Drivers\Web\WebDriver;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\NamedWebUser;
use Laravel\Converse\Thread;

it('is resolved for connections using the web driver', function (): void {
    $driver = Converse::connection('web');

    expect($driver)->toBeInstanceOf(WebDriver::class)
        ->and($driver->connection())->toBe('web')
        ->and($driver->platform())->toBe('web')
        ->and($driver)->not->toBeInstanceOf(ReceivesWebhooks::class)
        ->and($driver->events(['text' => 'hi']))->toBe([]);
});

it('cannot send outside a browser turn', function (): void {
    Converse::connection('web')->sendMessage(threadId('web'), 'Hi');
})->throws(DriverException::class, 'Connection [web] only answers inside a browser turn.');

it('names the web user through the contract the authenticatable provides', function (): void {
    $bot = Converse::bot('helper', CommandsOnlyBot::class)->connection('web');
    $thread = new Thread('web', 'user:7', directMessage: true, bot: 'helper');

    $message = Converse::connection('web')->event($bot, $thread, webChatInput('hello'), new NamedWebUser(['id' => 7]), 'm1');
    $command = Converse::connection('web')->event($bot, $thread, webChatInput('/help'), new NamedWebUser(['id' => 7]), 'm2');

    expect($message->user()->toArray())->toMatchArray(['id' => 'user-7', 'name' => 'Test User', 'username' => 'test'])
        ->and($command->user()->toArray())->toMatchArray(['id' => 'user-7', 'name' => 'Test User', 'username' => 'test']);
});

it('falls back to the auth identifier for a user with no contract', function (): void {
    $bot = Converse::bot('helper', CommandsOnlyBot::class)->connection('web');
    $thread = new Thread('web', 'user:7', directMessage: true, bot: 'helper');

    $message = Converse::connection('web')->event($bot, $thread, webChatInput('hello'), new GenericUser(['id' => 7]), 'm1');

    expect($message->user()->toArray())->toMatchArray(['id' => '7', 'name' => null, 'username' => null]);
});

function webChatInput(string $text): Chat
{
    return new Chat(['messages' => [['id' => 'm1', 'role' => 'user', 'content' => $text]]]);
}

class CommandsOnlyBot implements HandlesCommands
{
    public function handleCommand(Command $command): void {}
}
