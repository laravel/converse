<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesDirectMessages;
use Laravel\Converse\Enums\MessageType;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Models\ThreadEvent;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;

beforeEach(function (): void {
    $this->actingAs(new GenericUser(['id' => 7]));
});

it('routes a slash command to the command handler', function (): void {
    Converse::bot('helper', CommandsAndMessagesBot::class)->connection('web');

    postWebTurn('/help billing', 'helper')->assertAccepted();

    expect(runTextDeltas())->toBe(['/help billing', 'Command help with billing.'])
        ->and(Run::query()->sole()->status)->toBe(RunStatus::Completed);
});

it('keeps the command in the transcript after a reload', function (): void {
    Converse::bot('helper', CommandsAndMessagesBot::class)->connection('web');

    postWebTurn('/help billing', 'helper');

    $row = MessageModel::query()->where('role', 'user')->sole();

    expect($row->type)->toBe(MessageType::Command)
        ->and($row->external_id)->toBe('m1')
        ->and(collect(Converse::chat('helper')->toArray()['messages'])->pluck('content')->all())->toBe(['/help billing', 'Command help with billing.']);
});

it('answers a command only once, however often it is sent', function (): void {
    Converse::bot('helper', CommandsAndMessagesBot::class)->connection('web');

    postWebTurn('/help', 'helper')->assertAccepted();
    postWebTurn('/help', 'helper')->assertStatus(409)->assertJson(['message' => 'This message was already sent.']);

    expect(MessageModel::query()->where('role', 'bot')->count())->toBe(1);
});

it('answers a stored command only once, even when its run did not complete', function (): void {
    Converse::bot('helper', CommandsAndMessagesBot::class)->connection('web');

    postWebTurn('/help', 'helper')->assertAccepted();
    Run::query()->update(['status' => RunStatus::Failed]);

    postWebTurn('/help', 'helper')->assertStatus(409)->assertJson(['message' => 'This message was already sent.']);
});

it('routes plain text as a message', function (): void {
    Converse::bot('helper', CommandsAndMessagesBot::class)->connection('web');

    postWebTurn('hello', 'helper');

    expect(runTextDeltas())->toBe(['hello', 'Message: hello']);
});

it('routes a slash as text when the bot has no command handler', function (): void {
    Converse::bot('helper', MessagesOnlyBot::class)->connection('web');

    postWebTurn('/unknown', 'helper')->assertAccepted();

    expect(runTextDeltas())->toBe(['/unknown', 'Message: /unknown']);
});

it('prompts an agent with a slash when it has no command handler', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    postWebTurn('/help')->assertAccepted();

    PersistentMemoryAgent::assertPrompted('/help');
});

it('keeps a command answered by an agent bot handler after a reload', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    Converse::agent('support', PersistentMemoryAgent::class)->handler(CommandsAndMessagesBot::class)->connection('web');

    postWebTurn('/help billing')->assertAccepted();

    ThreadEvent::query()->delete();

    $chat = Converse::chat('support')->toArray();

    expect($chat['threadId'])->toBe('thread-1')
        ->and(collect($chat['messages'])->pluck('content')->all())->toBe(['/help billing', 'Command help with billing.']);

    PersistentMemoryAgent::assertNeverPrompted();
});

it('runs a queued command on a worker', function (): void {
    Queue::fake();

    config()->set('converse.connections.web.queue', true);

    Converse::bot('helper', CommandsAndMessagesBot::class)->connection('web');

    postWebTurn('/help queue', 'helper');

    workQueuedWebTurns();

    expect(runTextDeltas())->toBe(['/help queue', 'Command help with queue.']);
});

it('refuses files sent with a slash command before claiming a run', function (array $payload): void {
    Converse::bot('helper', CommandsAndMessagesBot::class)->connection('web');

    $this->withHeaders(['Accept' => 'application/json'])->post('/converse/helper/web', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['files' => 'Files may not be sent with a command.']);

    expect(Run::query()->count())->toBe(0)
        ->and(MessageModel::query()->count())->toBe(0);
})->with([
    'an upload' => fn (): array => webTurnPayload('/help billing', extra: ['files' => [UploadedFile::fake()->createWithContent('receipt.png', pngBytes())]]),
    'a sent file part' => fn (): array => webTurnPayload([['type' => 'text', 'text' => '/help billing'], webImagePart()]),
]);

it('hands the files sent with slash text to a bot without commands', function (): void {
    Storage::fake('attachments');
    config()->set('converse.attachments.disk', 'attachments');

    Converse::bot('helper', MessagesOnlyBot::class)->connection('web');

    $this->postJson('/converse/helper/web', webTurnPayload([['type' => 'text', 'text' => '/help billing'], webImagePart()]))->assertAccepted();

    expect(MessageModel::query()->where('role', 'user')->sole()->attachments)->toHaveCount(1);
});

class CommandsAndMessagesBot implements HandlesCommands, HandlesDirectMessages
{
    public function handleCommand(Command $command): void
    {
        $command->thread()->send("Command {$command->name()} with {$command->text()}.");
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
