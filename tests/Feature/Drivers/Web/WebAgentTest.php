<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\AgentUserInteraction\AgentUserInteraction;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Converse\Ai\AgentTurn;
use Laravel\Converse\Ai\Tools\ListUsers;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Drivers\Web\WebTranscript;
use Laravel\Converse\Drivers\Web\WebTurnFactory;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Models\RunEvent;
use Laravel\Converse\Runs\RunWriters;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;
use Laravel\Converse\Tests\Fixtures\SupportAgent;
use Laravel\Converse\Tests\Fixtures\ToolAgent;
use Laravel\Converse\Tests\Fixtures\TraitMemoryAgent;
use Laravel\Converse\ThreadContext;

beforeEach(function (): void {
    ToolAgent::$declared = [];
    ToolAgent::$resolved = [];
    ContextRecordingAgent::$thread = null;
    ContextRecordingAgent::$writing = false;
    DirectMessageHandler::$callback = null;

    PersistentMemoryAgent::fake(['Hello!']);
    ContextRecordingAgent::fake(['Hello!']);

    $this->actingAs(new GenericUser(['id' => 7]));
});

function sendWebAgentTurn(string $bot = 'support'): void
{
    test()->postJson("/converse/{$bot}/web", ['threadId' => 'thread-1', 'messages' => [['id' => 'm1', 'role' => 'user', 'content' => 'Hi there']]])->assertAccepted();
}

it('gives a web agent the default toolset without the tools the web cannot use', function (): void {
    Converse::agent('support', ToolAgent::class)->connection('web');

    sendWebAgentTurn();

    expect(ToolAgent::$resolved)->toBe(['ListMessages', 'ListUsers', 'GetUser', 'GetChannel', 'CreateSubscription', 'DeleteSubscription']);
});

it('leaves out the tools a web agent bot excludes', function (): void {
    Converse::agent('support', ToolAgent::class)->connection('web')->withoutTools(ListUsers::class);

    sendWebAgentTurn();

    expect(ToolAgent::$resolved)->not->toContain('ListUsers');
});

it('streams a web agent inside its thread context and run', function (): void {
    Converse::agent('support', ContextRecordingAgent::class)->connection('web');

    sendWebAgentTurn();

    expect(ContextRecordingAgent::$thread)->toBe('thread-1')
        ->and(ContextRecordingAgent::$writing)->toBeTrue();
});

it('answers a web agent bot through its explicit direct message handler', function (): void {
    DirectMessageHandler::$callback = fn (Message $message): SentMessage => $message->thread()->send("Handled: {$message->text()}");

    Converse::agent('support', PersistentMemoryAgent::class)->withHandler(DirectMessageHandler::class)->connection('web');

    sendWebAgentTurn();

    expect(RunEvent::query()->orderBy('sequence')->pluck('payload')->where('type', 'TEXT_MESSAGE_CONTENT')->pluck('delta')->all())->toBe(['Hi there', 'Handled: Hi there']);

    PersistentMemoryAgent::assertNeverPrompted();
});

it('keeps a web agent bot handler turn in the transcript once its run log is gone', function (): void {
    DirectMessageHandler::$callback = fn (Message $message): SentMessage => $message->thread()->send("Handled: {$message->text()}");

    Converse::agent('support', PersistentMemoryAgent::class)->withHandler(DirectMessageHandler::class)->connection('web');

    sendWebAgentTurn();

    RunEvent::query()->delete();

    $chat = Converse::chat('support');

    expect($chat['threadId'])->toBe('thread-1')
        ->and(collect($chat['messages'])->map(fn (array $message): array => [$message['role'], $message['content']])->all())->toBe([
            ['user', 'Hi there'],
            ['assistant', 'Handled: Hi there'],
        ])
        ->and($chat['messages'][0]['id'])->toBe('m1');
});

it('hands a reload the web agent bot handler turn that was cancelled before it answered', function (): void {
    DirectMessageHandler::$callback = function (Message $message): void {
        app(RunStore::class)->finish(Run::query()->sole()->id, RunStatus::Cancelled);
    };

    Converse::agent('support', PersistentMemoryAgent::class)->withHandler(DirectMessageHandler::class)->connection('web');

    sendWebAgentTurn();

    $runId = Run::query()->sole()->id;

    RunEvent::query()->create(['run_id' => $runId, 'sequence' => 99, 'payload' => ['type' => 'RUN_CANCELLED']]);

    expect(Converse::chat('support')['resume'])->toBe(['threadId' => 'thread-1', 'runId' => $runId]);
});

it('keeps agent turns and handler turns of a web agent bot in order after a reload', function (): void {
    Date::setTestNow('2026-09-25 10:00:00');

    Converse::agent('support', PersistentMemoryAgent::class)->withHandler(AgentCommandHandler::class)->connection('web');

    sendWebAgentTurn();

    $this->travel(1)->second();

    $this->postJson('/converse/support/web', ['threadId' => 'thread-1', 'messages' => [['id' => 'm2', 'role' => 'user', 'content' => '/help billing']]])->assertAccepted();

    RunEvent::query()->delete();

    $messages = Converse::chat('support')['messages'];

    expect(collect($messages)->map(fn (array $message): array => [$message['role'], $message['content']])->all())->toBe([
        ['user', 'Hi there'],
        ['assistant', 'Hello!'],
        ['user', '/help billing'],
        ['assistant', 'Command help with billing.'],
    ])
        ->and(collect($messages)->pluck('createdAt')->all())->toBe([
            '2026-09-25T10:00:00+00:00',
            '2026-09-25T10:00:00+00:00',
            '2026-09-25T10:00:01+00:00',
            '2026-09-25T10:00:01+00:00',
        ])
        ->and(app(WebTranscript::class)->newestUserMessageId(webThread(bot: 'support')))->toBeNull();
});

it('hands a reload the stored assistant parts in the order they streamed', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    sendWebAgentTurn();

    DB::table('agent_conversation_messages')->where('role', 'assistant')->update(['steps' => json_encode([
        ['reasoning' => 'Looking the user up.', 'content' => '', 'tool_calls' => [['id' => 'call-1', 'name' => 'ListUsers', 'arguments' => ['limit' => 1], 'result' => 'Taylor']]],
        ['reasoning' => '', 'content' => 'Hello!', 'tool_calls' => []],
    ])]);

    $messages = Converse::chat('support')['messages'];

    expect(collect($messages)->map(fn (array $message): array => [$message['role'], $message['parts'] ?? null])->all())->toBe([
        ['user', null],
        ['assistant', [
            ['type' => 'reasoning', 'text' => 'Looking the user up.'],
            ['type' => 'tool', 'toolCallId' => 'call-1'],
            ['type' => 'text', 'text' => 'Hello!'],
        ]],
        ['tool', null],
    ]);
});

it('hands approval decisions to the agent even when a handler takes direct messages', function (): void {
    $bot = Converse::agent('support', PersistentMemoryAgent::class)->withHandler(DirectMessageHandler::class)->connection('web');
    $user = new GenericUser(['id' => 7]);
    $driver = app(BotRegistrar::class)->webConnection('support');
    $thread = $driver->thread($user, 'thread-1', 'support');
    $input = AgentUserInteraction::chat(['threadId' => 'thread-1', 'runId' => 'run-1', 'messages' => [], 'resume' => [['interruptId' => 'call-1', 'status' => 'resolved', 'payload' => ['approved' => true]]]]);

    $turn = app(WebTurnFactory::class)->make($bot, $driver->event($bot, $thread, $input, $user), $thread, $input, $user, 'run-1');

    expect($turn)->toBeInstanceOf(AgentTurn::class);
});

it('refuses to bind an agent class that forgets its conversation to a web connection', function (): void {
    Converse::agent('support', SupportAgent::class)->connection('slack', 'web');
})->throws(InvalidBotException::class, 'Bot [support] cannot bind agent ['.SupportAgent::class.'] to a web connection.');

it('binds an agent that remembers through the trait alone', function (): void {
    expect(Converse::agent('support', TraitMemoryAgent::class)->connection('web')->hasConnection('web'))->toBeTrue();
});

it('lets an agent that forgets its conversation run on other connections', function (): void {
    expect(Converse::agent('support', SupportAgent::class)->connection('slack')->hasConnection('slack'))->toBeTrue();
});

it('refuses a resolved agent that forgets its conversation on its first web turn', function (): void {
    Converse::agent('support', fn (): SupportAgent => new SupportAgent)->connection('web');

    $this->withoutExceptionHandling();

    sendWebAgentTurn();
})->throws(InvalidBotException::class, 'Bot [support] cannot bind agent ['.SupportAgent::class.'] to a web connection.');

it('builds the chat payload while Converse is faked', function (): void {
    Converse::fake();

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    expect(Converse::chat('support')['endpoint'])->toBe('/converse/support/web');
});

class ContextRecordingAgent extends PersistentMemoryAgent
{
    public static ?string $thread = null;

    public static bool $writing = false;

    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        $thread = app(ThreadContext::class)->thread();

        static::$thread = $thread?->id();
        static::$writing = $thread !== null && app(RunWriters::class)->for($thread) !== null;

        return parent::stream($prompt, $attachments, $provider, $model, $timeout);
    }
}

class AgentCommandHandler implements HandlesCommands
{
    public function handleCommand(Command $command): void
    {
        $command->thread()->send("Command {$command->command()} with {$command->text()}.");
    }
}

it('has no newest user message before the agent conversation starts', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    expect(app(WebTranscript::class)->newestUserMessageId(webThread(bot: 'support')))->toBeNull();
});
