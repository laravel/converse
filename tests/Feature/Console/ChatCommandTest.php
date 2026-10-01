<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Contracts\HandlesActions;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesMessages;
use Laravel\Converse\Facades\Converse;

class TerminalBot implements HandlesActions, HandlesCommands, HandlesMessages
{
    public function handleCommand(Command $command): void
    {
        $command->thread()->send("Ran {$command->command()} with [{$command->text()}].");
    }

    public function handleMessage(Message $message): void
    {
        if ($message->text() === 'card') {
            $message->thread()->send(Card::make('Approval required')->add(Actions::make(
                Button::make('approve')->withLabel('Approve')->withValue('yes'),
                LinkButton::make('Docs', 'https://laravel.com/docs'),
            )));

            return;
        }

        if ($message->text() === 'boom') {
            throw new RuntimeException('The handler exploded.');
        }

        $message->thread()->send('You said: '.$message->text());
    }

    public function handleAction(Action $action): void
    {
        $action->thread()->send("Handled {$action->actionId()} with {$action->value()}.");
    }
}

beforeEach(function (): void {
    Converse::bot('support', TerminalBot::class)->connection('slack');
});

it('sends what the user types to the bot and prints the reply', function (): void {
    $this->artisan('converse:chat support')
        ->expectsQuestion('You', 'Hello there')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain('You said: Hello there')
        ->assertSuccessful();
});

it('refuses to open a conversation when nothing can be typed into it', function (): void {
    $this->artisan('converse:chat support --no-interaction')
        ->expectsOutputToContain('Pass a prompt to preview a single message')
        ->assertFailed();
});

it('dispatches the control the user picks from the last card', function (): void {
    $this->artisan('converse:chat support')
        ->expectsQuestion('You', 'card')
        ->expectsQuestion('Choose an action', '0')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain(' 1  Approve')
        ->expectsOutputToContain('Handled approve with yes.')
        ->assertSuccessful();
});

it('keeps talking when no control is picked', function (): void {
    $this->artisan('converse:chat support')
        ->expectsQuestion('You', 'card')
        ->expectsQuestion('Choose an action', '-1')
        ->expectsQuestion('You', 'exit')
        ->assertSuccessful();
});

it('prints the destination of a control that only opens a link', function (): void {
    $this->artisan('converse:chat support')
        ->expectsQuestion('You', 'card')
        ->expectsQuestion('Choose an action', '1')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain('That button opens https://laravel.com/docs.')
        ->assertSuccessful();
});

it('reports a failing turn without ending the conversation', function (): void {
    $this->artisan('converse:chat support')
        ->expectsQuestion('You', 'boom')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain('The handler exploded.')
        ->assertSuccessful();
});

it('sends a slash command to the command handler', function (): void {
    $this->artisan('converse:chat support')
        ->expectsQuestion('You', '/refund order 1042')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain('Ran refund with [order 1042].')
        ->assertSuccessful();
});

it('talks to the only registered bot when none is given', function (): void {
    $this->artisan('converse:chat')
        ->expectsQuestion('You', 'Hello there')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain('You said: Hello there')
        ->assertSuccessful();
});

it('requires a bot when several are registered', function (): void {
    Converse::bot('sales', TerminalBot::class);

    $this->artisan('converse:chat')
        ->expectsOutputToContain('Pass the bot to talk to: [support, sales].')
        ->assertFailed();
});

it('fails when the bot is not registered', function (): void {
    $this->artisan('converse:chat unknown')
        ->expectsOutputToContain('Bot [unknown] is not registered.')
        ->assertFailed();
});

it('fails when the connection is not defined', function (): void {
    Converse::bot('sales', TerminalBot::class)->connection('slack');

    $this->artisan('converse:chat sales --connection=discord')
        ->expectsOutputToContain('Bot [sales] is not bound to the [discord] connection.')
        ->assertFailed();
});

it('talks to a bot that was never bound to a chat platform', function (): void {
    Converse::bot('local', TerminalBot::class);

    $this->artisan('converse:chat local')
        ->expectsQuestion('You', 'Hello there')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain('You said: Hello there')
        ->assertSuccessful();
});

it('fails when the connection does not use the terminal driver', function (): void {
    Converse::bot('sales', TerminalBot::class)->connection('slack');

    $this->artisan('converse:chat sales --connection=slack')
        ->expectsOutputToContain('Connection [slack] does not use the [terminal] driver.')
        ->assertFailed();
});

it('opens with a header naming the bot, its kind, and its connections', function (): void {
    $this->artisan('converse:chat support')
        ->expectsQuestion('You', 'exit')
        ->expectsOutputToContain('handler · slack, terminal')
        ->assertSuccessful();
});

it('sends a single prompt, prints the reply, and leaves', function (): void {
    expect(Artisan::call('converse:chat', ['bot' => 'support', 'prompt' => 'Hello there']))->toBe(0)
        ->and(Artisan::output())
        ->toContain('support', 'handler · slack, terminal')
        ->toContain('Previewing a single message.')
        ->toContain('you', 'Hello there')
        ->toContain('You said: Hello there');
});

it('previews a card, controls and all, without waiting for a choice', function (): void {
    expect(Artisan::call('converse:chat', ['bot' => 'support', 'prompt' => 'card']))->toBe(0)
        ->and(Artisan::output())->toContain('Approval required', ' 1  Approve', ' 2  Docs');
});

it('names an agent bot as an agent in the header', function (): void {
    Converse::agent('concierge', fn (): TerminalBot => new TerminalBot);

    expect(Artisan::call('converse:chat', ['bot' => 'concierge', 'prompt' => 'Hello']))->toBe(0)
        ->and(Artisan::output())->toContain('agent · terminal');
});
