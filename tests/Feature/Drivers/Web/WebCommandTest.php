<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesDirectMessages;
use Laravel\Converse\Enums\MessageType;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\RunWebTurn;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Models\RunEvent;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;

beforeEach(function (): void {
    $this->actingAs(new GenericUser(['id' => 7]));
});

function sendText(string $text, string $id = 'm1', string $bot = 'helper'): TestResponse
{
    return test()->postJson("/converse/{$bot}/web", ['threadId' => 'thread-1', 'messages' => [['id' => $id, 'role' => 'user', 'content' => $text]]]);
}

/**
 * @return list<string>
 */
function sentTexts(): array
{
    return RunEvent::query()->orderBy('sequence')->pluck('payload')->where('type', 'TEXT_MESSAGE_CONTENT')->pluck('delta')->values()->all();
}

it('routes a slash command to the command handler', function (): void {
    Converse::bot('helper', CommandsAndMessagesBot::class)->connection('web');

    sendText('/help billing')->assertAccepted();

    expect(sentTexts())->toBe(['/help billing', 'Command help with billing.'])
        ->and(Run::query()->sole()->status)->toBe(RunStatus::Completed);
});

it('keeps the command in the transcript after a reload', function (): void {
    Converse::bot('helper', CommandsAndMessagesBot::class)->connection('web');

    sendText('/help billing');

    $row = MessageModel::query()->where('role', 'user')->sole();

    expect($row->type)->toBe(MessageType::Command)
        ->and($row->external_id)->toBe('m1')
        ->and(collect(Converse::chat('helper')['messages'])->pluck('content')->all())->toBe(['/help billing', 'Command help with billing.']);
});

it('answers a command only once, however often it is sent', function (): void {
    Converse::bot('helper', CommandsAndMessagesBot::class)->connection('web');

    sendText('/help')->assertAccepted();
    sendText('/help')->assertStatus(409)->assertJson(['message' => 'This message was already sent.']);

    expect(MessageModel::query()->where('role', 'bot')->count())->toBe(1);
});

it('routes plain text as a message', function (): void {
    Converse::bot('helper', CommandsAndMessagesBot::class)->connection('web');

    sendText('hello');

    expect(sentTexts())->toBe(['hello', 'Message: hello']);
});

it('routes a slash as text when the bot has no command handler', function (): void {
    Converse::bot('helper', MessagesOnlyBot::class)->connection('web');

    sendText('/unknown')->assertAccepted();

    expect(sentTexts())->toBe(['/unknown', 'Message: /unknown']);
});

it('prompts an agent with a slash when it has no command handler', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    sendText('/help', bot: 'support')->assertAccepted();

    PersistentMemoryAgent::assertPrompted('/help');
});

it('keeps a command answered by an agent bot handler after a reload', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    Converse::agent('support', PersistentMemoryAgent::class)->withHandler(CommandsAndMessagesBot::class)->connection('web');

    sendText('/help billing', bot: 'support')->assertAccepted();

    RunEvent::query()->delete();

    $chat = Converse::chat('support');

    expect($chat['threadId'])->toBe('thread-1')
        ->and(collect($chat['messages'])->pluck('content')->all())->toBe(['/help billing', 'Command help with billing.']);

    PersistentMemoryAgent::assertNeverPrompted();
});

it('runs a queued command on a worker', function (): void {
    Queue::fake();

    config()->set('converse.connections.web.execution', 'queued');

    Converse::bot('helper', CommandsAndMessagesBot::class)->connection('web');

    sendText('/help queue');

    Queue::pushed(RunWebTurn::class)->each(fn (RunWebTurn $job) => app()->call([unserialize(serialize($job)), 'handle']));

    expect(sentTexts())->toBe(['/help queue', 'Command help with queue.']);
});

class CommandsAndMessagesBot implements HandlesCommands, HandlesDirectMessages
{
    public function handleCommand(Command $command): void
    {
        $command->thread()->send("Command {$command->command()} with {$command->text()}.");
    }

    public function handleDirectMessage(Message $message): void
    {
        $message->thread()->send("Message: {$message->text()}");
    }
}

class MessagesOnlyBot implements HandlesDirectMessages
{
    public function handleDirectMessage(Message $message): void
    {
        $message->thread()->send("Message: {$message->text()}");
    }
}
