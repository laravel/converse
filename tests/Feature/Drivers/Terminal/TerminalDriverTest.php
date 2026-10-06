<?php

declare(strict_types=1);

use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Contracts\Drivers\ReceivesWebhooks;
use Laravel\Converse\Drivers\Terminal\TerminalDriver;
use Laravel\Converse\Drivers\Terminal\TerminalOutput;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\Thread;
use Symfony\Component\Console\Output\BufferedOutput;

function terminalDriver(): TerminalDriver
{
    $driver = Converse::connection('terminal');

    expect($driver)->toBeInstanceOf(TerminalDriver::class);

    return $driver;
}

function terminalBuffer(): BufferedOutput
{
    $buffer = new BufferedOutput;

    app()->instance(TerminalOutput::class, new TerminalOutput($buffer));

    return $buffer;
}

function terminalThread(?string $bot = 'support'): Thread
{
    return new Thread('terminal', TerminalDriver::CHANNEL, null, null, true, $bot);
}

it('resolves the terminal connection shipped with the package', function (): void {
    expect(terminalDriver()->platform())->toBe('terminal')
        ->and(terminalDriver()->connection())->toBe('terminal');
});

it('never receives webhooks', function (): void {
    expect(terminalDriver())->not->toBeInstanceOf(ReceivesWebhooks::class);
});

it('turns typed text into a direct message event', function (): void {
    [$event] = iterator_to_array(terminalDriver()->events(['text' => 'Hello there']));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->text())->toBe('Hello there')
        ->and($event->isDirectMessage())->toBeTrue()
        ->and($event->thread()->channel()->id())->toBe('terminal')
        ->and($event->user()->id())->toBe('you')
        ->and($event->id())->not->toBeNull();
});

it('accepts a channel, thread, user, and message id from the payload', function (): void {
    [$event] = iterator_to_array(terminalDriver()->events([
        'text' => 'Hello',
        'channel' => 'local',
        'thread' => 'session-1',
        'user' => 'nuno',
        'id' => 'message-1',
    ]));

    expect($event->thread()->channel()->id())->toBe('local')
        ->and($event->thread()->id())->toBe('session-1')
        ->and($event->user()->id())->toBe('nuno')
        ->and($event->id())->toBe('message-1');
});

it('turns a leading slash into a command event', function (): void {
    [$event] = iterator_to_array(terminalDriver()->events(['text' => '/refund  order 1042 ']));

    expect($event)->toBeInstanceOf(Command::class)
        ->and($event->command())->toBe('refund')
        ->and($event->text())->toBe('order 1042')
        ->and($event->isDirectMessage())->toBeTrue();
});

it('treats a lone slash as ordinary text', function (): void {
    [$event] = iterator_to_array(terminalDriver()->events(['text' => '/']));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->text())->toBe('/');
});

it('turns a chosen control into an action event', function (): void {
    [$event] = iterator_to_array(terminalDriver()->events(['action' => ['id' => 'approve', 'value' => 'token']]));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId())->toBe('approve')
        ->and($event->value())->toBe('token')
        ->and($event->isDirectMessage())->toBeTrue();
});

it('leaves the action value empty when the control carries none', function (): void {
    [$event] = iterator_to_array(terminalDriver()->events(['action' => ['id' => 'approve']]));

    expect($event->value())->toBeNull();
});

it('prints a reply beneath the name of the bot that sent it', function (): void {
    $buffer = terminalBuffer();

    $sent = terminalDriver()->sendMessage(terminalThread(), Markdown::make("First line\n\nSecond line"));

    expect($sent->id())->not->toBeEmpty()
        ->and($buffer->fetch())->toContain('support', '  First line', '  Second line');
});

it('falls back to the connection name when no bot owns the thread', function (): void {
    $buffer = terminalBuffer();

    terminalDriver()->sendMessage(terminalThread(bot: null), 'Hello');

    expect($buffer->fetch())->toContain('terminal', 'Hello');
});

it('prints card controls and remembers them until they are used', function (): void {
    $buffer = terminalBuffer();
    $driver = terminalDriver();

    expect($driver->actions())->toBeEmpty();

    $driver->sendMessage(terminalThread(), Card::make('Approval required')->withChildren(
        Text::make('The agent wants to use: search'),
        Actions::make(
            Button::make('approve')->withLabel('Approve')->withValue('yes'),
            Button::make('reject')->withLabel('Reject'),
        ),
    ));

    expect($buffer->fetch())->toContain('Approval required', ' 1  Approve', ' 2  Reject')
        ->and($driver->actions())->toHaveCount(2);

    $driver->forgetActions();

    expect($driver->actions())->toBeEmpty();
});

it('forgets the previous controls once a plain message follows', function (): void {
    terminalBuffer();
    $driver = terminalDriver();

    $driver->sendMessage(terminalThread(), Card::make()->add(Actions::make(Button::make('approve'))));
    $driver->sendMessage(terminalThread(), 'Never mind.');

    expect($driver->actions())->toBeEmpty();
});

it('prints the status of the bot while it works', function (): void {
    $buffer = terminalBuffer();

    terminalDriver()->updateStatus(terminalThread(), 'Running search_docs...');
    terminalDriver()->updateStatus(terminalThread());

    expect($buffer->fetch())->toContain('Running search_docs...', ThreadStatus::Thinking->value);
});

it('prints nothing when the bot goes idle', function (): void {
    $buffer = terminalBuffer();

    terminalDriver()->updateStatus(terminalThread(), ThreadStatus::Idle);

    expect($buffer->fetch())->toBeEmpty();
});

it('supports typing indicators but not editing or reactions', function (): void {
    $thread = terminalThread(bot: null);

    expect($thread->supports(Capability::UpdateStatus))->toBeTrue()
        ->and($thread->supports(Capability::EditMessage))->toBeFalse()
        ->and($thread->supports(Capability::AddReaction))->toBeFalse()
        ->and($thread->supports(Capability::DownloadAttachment))->toBeFalse();
});

it('writes to the console when no other output has been bound', function (): void {
    expect(app(TerminalOutput::class))->toBeInstanceOf(TerminalOutput::class);
});
