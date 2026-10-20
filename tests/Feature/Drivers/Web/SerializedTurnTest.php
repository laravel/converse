<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Converse\Ai\AgentParticipant;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesDirectMessages;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Tests\Fixtures\NamedWebUser;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;

beforeEach(function (): void {
    $this->loadLaravelMigrations();

    config()->set('converse.connections.web.queue', true);
    config()->set('converse.queue.connection', 'database');
    config()->set('converse.queue.name', 'converse');
    config()->set('queue.connections.database.retry_after', 700);

    $this->actingAs(new NamedWebUser(['id' => 7]));
});

function workDatabaseQueue(): void
{
    expect(DB::table('jobs')->where('queue', 'converse')->count())->toBe(1);

    test()->artisan('queue:work', ['connection' => 'database', '--queue' => 'converse', '--once' => true, '--stop-when-empty' => true])->assertSuccessful();
}

it('runs a handler message through a serializing queue', function (): void {
    Converse::bot('helper', SerializedEventBot::class)->connection('web');

    postWebTurn('hello', 'helper')->assertAccepted();
    workDatabaseQueue();

    expect(runTextDeltas())->toBe(['hello', 'Message hello from Test User on helper.'])
        ->and(Run::query()->sole()->status)->toBe(RunStatus::Completed);
});

it('runs a command through a serializing queue', function (): void {
    Converse::bot('helper', SerializedEventBot::class)->connection('web');

    postWebTurn('/help billing', 'helper')->assertAccepted();
    workDatabaseQueue();

    expect(runTextDeltas())->toBe(['/help billing', 'Command help with billing from Test User on helper.'])
        ->and(Run::query()->sole()->status)->toBe(RunStatus::Completed);
});

it('runs an agent message through a serializing queue', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    postWebTurn('hi')->assertAccepted();
    workDatabaseQueue();

    expect(Run::query()->sole()->status)->toBe(RunStatus::Completed)
        ->and(DB::table('agent_conversation_messages')->pluck('content')->all())->toBe(['hi', 'Hello!']);
});

it('runs an agent message without a resolved user through a serializing queue', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    Converse::resolveUsersUsing(fn (): null => null);
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web')->allowGuests();

    postWebTurn('hi')->assertAccepted();
    workDatabaseQueue();

    expect(Run::query()->sole()->status)->toBe(RunStatus::Completed)
        ->and(DB::table('agent_conversations')->sole()->participant_type)->toBe(AgentParticipant::class)
        ->and(DB::table('agent_conversation_messages')->pluck('content')->all())->toBe(['hi', 'Hello!']);
});

class SerializedEventBot implements HandlesCommands, HandlesDirectMessages
{
    public function handleCommand(Command $command): void
    {
        $command->thread()->send("Command {$command->command()} with {$command->text()} from {$command->user()->name()} on {$command->thread()->bot()}.");
    }

    public function handleDirectMessage(Message $message): void
    {
        $message->thread()->send("Message {$message->text()} from {$message->user()->name()} on {$message->thread()->bot()}.");
    }
}
