<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\AgentUserInteraction\AgentUserInteraction;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Converse\Ai\AgentTurn;
use Laravel\Converse\Ai\Tools\ListMessages;
use Laravel\Converse\Ai\Tools\SendCard;
use Laravel\Converse\Ai\Tools\SendMessage;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Drivers\Web\WebTranscript;
use Laravel\Converse\Drivers\Web\WebTurnFactory;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Models\ThreadEvent;
use Laravel\Converse\Runs\RunWriters;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Storage\DatabaseRunStore;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;
use Laravel\Converse\Tests\Fixtures\SupportAgent;
use Laravel\Converse\Tests\Fixtures\ToolAgent;
use Laravel\Converse\Tests\Fixtures\TraitMemoryAgent;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\ThreadEventRange;

beforeEach(function (): void {
    Storage::fake('attachments');

    config()->set('converse.attachments.disk', 'attachments');

    ToolAgent::$declared = [];
    ToolAgent::$resolved = [];
    ContextRecordingAgent::$thread = null;
    ContextRecordingAgent::$writing = false;
    DirectMessageHandler::$callback = null;

    PersistentMemoryAgent::fake(['Hello!']);
    ContextRecordingAgent::fake(['Hello!']);

    $this->actingAs(new GenericUser(['id' => 7]));
});

it('gives a web agent none of the default tools', function (): void {
    Converse::agent('support', ToolAgent::class)->connection('web');

    postWebTurn()->assertAccepted();

    expect(ToolAgent::$resolved)->toBeEmpty();
});

it('keeps the tools a web agent declares unless a declared tool does not register on web', function (): void {
    ToolAgent::$declared = [SendMessage::class, ListMessages::class, SendCard::class];

    Converse::agent('support', ToolAgent::class)->connection('web');

    postWebTurn()->assertAccepted();

    expect(ToolAgent::$resolved)->toBe(['SendMessage', 'SendCard']);
});

it('hands the agent closure the sender as the participant when the turn runs in the request process', function (Closure $configure): void {
    $configure();

    $participants = [];

    Converse::agent('assistant', function (object $participant) use (&$participants): PersistentMemoryAgent {
        $participants[] = $participant;

        return new PersistentMemoryAgent;
    })->connection('web');

    postWebTurn(bot: 'assistant')->assertAccepted();

    expect(collect($participants)->map(fn (GenericUser $user): int => $user->getAuthIdentifier())->all())->toBe([7, 7])
        ->and(Run::query()->sole()->status)->toBe(RunStatus::Completed);
})->with([
    'sync queue connection' => fn (): mixed => config()->set('queue.default', 'sync'),
    'queue disabled' => fn (): mixed => config()->set('converse.connections.web.queue', false),
]);

it('streams a web agent inside its thread context and run', function (): void {
    Converse::agent('support', ContextRecordingAgent::class)->connection('web');

    postWebTurn()->assertAccepted();

    expect(ContextRecordingAgent::$thread)->toBe('thread-1')
        ->and(ContextRecordingAgent::$writing)->toBeTrue();
});

it('answers a web agent bot through its explicit direct message handler', function (): void {
    DirectMessageHandler::$callback = fn (Message $message): SentMessage => $message->thread()->send("Handled: {$message->text()}");

    Converse::agent('support', PersistentMemoryAgent::class)->handler(DirectMessageHandler::class)->connection('web');

    postWebTurn()->assertAccepted();

    expect(runTextDeltas())->toBe(['Hi there', 'Handled: Hi there']);

    PersistentMemoryAgent::assertNeverPrompted();
});

it('keeps a web agent bot handler turn in the transcript once its run log is gone', function (): void {
    DirectMessageHandler::$callback = fn (Message $message): SentMessage => $message->thread()->send("Handled: {$message->text()}");

    Converse::agent('support', PersistentMemoryAgent::class)->handler(DirectMessageHandler::class)->connection('web');

    postWebTurn()->assertAccepted();

    ThreadEvent::query()->delete();

    $chat = Converse::chat('support')->toArray();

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

    Converse::agent('support', PersistentMemoryAgent::class)->handler(DirectMessageHandler::class)->connection('web');

    postWebTurn()->assertAccepted();

    expect(Run::query()->sole()->status)->toBe(RunStatus::Cancelled)
        ->and(Converse::chat('support')->toArray()['offset'])->toBe(0);
});

it('keeps agent turns and handler turns of a web agent bot in order after a reload', function (): void {
    Date::setTestNow('2026-09-25 10:00:00');

    Converse::agent('support', PersistentMemoryAgent::class)->handler(AgentCommandHandler::class)->connection('web');

    postWebTurn()->assertAccepted();

    $this->travel(1)->second();

    postWebTurn('/help billing', messageId: 'm2')->assertAccepted();

    ThreadEvent::query()->delete();

    $messages = Converse::chat('support')->toArray()['messages'];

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

it('runs agent bot middleware once per message, in the request', function (): void {
    $users = [];

    Converse::agent('support', PersistentMemoryAgent::class)
        ->connection('web')
        ->middleware(function (BotEvent $event, Closure $next) use (&$users): mixed {
            $users[] = auth()->id();

            return $next($event);
        });

    postWebTurn()->assertAccepted();

    expect($users)->toBe([7])
        ->and(runTextDeltas())->toBe(['Hi there', 'Hello!']);
});

it('prompts and remembers the message bot middleware rewrote for a web agent', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)
        ->connection('web')
        ->middleware(fn (Message $message, Closure $next): mixed => $next($message->withText('Rewritten')));

    postWebTurn()->assertAccepted();

    PersistentMemoryAgent::assertPrompted('Rewritten');

    expect(DB::table('agent_conversation_messages')->where('role', 'user')->pluck('content')->all())->toBe(['Rewritten'])
        ->and(runTextDeltas())->toBe(['Rewritten', 'Hello!']);
});

it('keeps the attachments of a message bot middleware rewrote', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)
        ->connection('web')
        ->middleware(fn (Message $message, Closure $next): mixed => $next($message->withText('Rewritten')));

    $this->postJson('/converse/support/web', webTurnPayload([
        ['type' => 'text', 'text' => 'Look at this'],
        webImagePart(),
        ['type' => 'text', 'text' => 'please'],
    ]))->assertAccepted();

    PersistentMemoryAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->prompt === 'Rewritten' && $prompt->attachments->count() === 1);
});

it('hands bot middleware on a web agent the stored attachments', function (): void {
    $seen = null;

    Converse::agent('support', PersistentMemoryAgent::class)
        ->connection('web')
        ->middleware(function (Message $message, Closure $next) use (&$seen): mixed {
            $seen = $message->attachments()->first();

            return $next($message);
        });

    $this->postJson('/converse/support/web', webTurnPayload([
        ['type' => 'text', 'text' => 'Look at this'],
        [...webImagePart(), 'metadata' => ['filename' => '../receipt.png']],
    ]))->assertAccepted();

    expect($seen)->toBeInstanceOf(Attachment::class)
        ->and($seen->isStored())->toBeTrue()
        ->and($seen->name())->toBe('receipt.png')
        ->and(Storage::disk('attachments')->exists((string) $seen->path()))->toBeTrue();
});

it('echoes no prompt for a blank message bot middleware dropped', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)
        ->connection('web')
        ->middleware(function (Message $message, Closure $next): null {
            $message->thread()->send('Please upgrade to keep chatting.');

            return null;
        });

    postWebTurn('')->assertAccepted();

    expect(threadEventTypes())->toBe([
        'RUN_STARTED',
        'TEXT_MESSAGE_START', 'TEXT_MESSAGE_CONTENT', 'TEXT_MESSAGE_END',
        'RUN_FINISHED',
    ])
        ->and(runTextDeltas())->toBe(['Please upgrade to keep chatting.']);
});

it('answers with what bot middleware sent before it dropped a message to a web agent', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)
        ->connection('web')
        ->middleware(function (Message $message, Closure $next): null {
            $message->thread()->send('Please upgrade to keep chatting.');

            return null;
        });

    postWebTurn()->assertAccepted()->assertJson(['offset' => 0]);

    expect(threadEventTypes())->toBe([
        'TEXT_MESSAGE_START', 'TEXT_MESSAGE_CONTENT', 'TEXT_MESSAGE_END',
        'RUN_STARTED',
        'TEXT_MESSAGE_START', 'TEXT_MESSAGE_CONTENT', 'TEXT_MESSAGE_END',
        'RUN_FINISHED',
    ])
        ->and(runTextDeltas())->toBe(['Hi there', 'Please upgrade to keep chatting.'])
        ->and(Run::query()->sole()->status)->toBe(RunStatus::Completed)
        ->and(DB::table('agent_conversation_messages')->count())->toBe(0);

    PersistentMemoryAgent::assertNeverPrompted();
});

it('leaves a message bot middleware dropped out of what the web agent remembers', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)
        ->connection('web')
        ->middleware(function (Message $message, Closure $next): mixed {
            if ($message->text() === 'Hi there') {
                $message->thread()->send('Please upgrade to keep chatting.');

                return null;
            }

            return $next($message);
        });

    postWebTurn()->assertAccepted();
    postWebTurn('Again', messageId: 'm2')->assertAccepted();

    expect(DB::table('agent_conversation_messages')->where('role', 'user')->pluck('content')->all())->toBe(['Again']);
});

it('frees the thread when writing what bot middleware sent fails', function (): void {
    app()->instance(RunStore::class, new class extends DatabaseRunStore
    {
        public function appendPrompt(string $runId, ?string $messageId, array $payloads): ThreadEventRange
        {
            throw new RuntimeException('The database went away.');
        }
    });

    Converse::agent('support', PersistentMemoryAgent::class)
        ->connection('web')
        ->middleware(function (Message $message, Closure $next): null {
            $message->thread()->send('Please upgrade to keep chatting.');

            return null;
        });

    postWebTurn()->assertServerError();

    expect(Run::query()->sole()->status)->toBe(RunStatus::Failed);
});

it('streams what bot middleware sent before it let a message through to a web agent', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)
        ->connection('web')
        ->middleware(function (Message $message, Closure $next): mixed {
            $message->thread()->send('Heads up: this one is on us.');

            return $next($message);
        });

    postWebTurn()->assertAccepted();

    expect(runTextDeltas())->toBe(['Hi there', 'Heads up: this one is on us.', 'Hello!'])
        ->and(collect(threadEventTypes())->filter(fn (string $type): bool => $type === 'RUN_STARTED')->count())->toBe(1)
        ->and(Run::query()->sole()->status)->toBe(RunStatus::Completed);
});

it('stores what bot middleware sent once, when a retried message is already answered', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)
        ->connection('web')
        ->middleware(function (Message $message, Closure $next): null {
            $message->thread()->send('Please upgrade to keep chatting.');

            return null;
        });

    postWebTurn()->assertAccepted();
    postWebTurn()->assertStatus(409);

    expect(DB::table('converse_messages')->where('role', 'bot')->pluck('text')->all())->toBe(['Please upgrade to keep chatting.']);
});

it('stores nothing bot middleware sent when the thread is busy', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)
        ->connection('web')
        ->middleware(function (Message $message, Closure $next): mixed {
            $message->thread()->send('Heads up: this one is on us.');

            return $next($message);
        });

    app(RunStore::class)->claim(webThread(), 'live-run', 30);

    postWebTurn()->assertStatus(409);

    expect(DB::table('converse_messages')->count())->toBe(0);
});

it('shows a message bot middleware dropped next to what it sent once the chat reloads', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)
        ->connection('web')
        ->middleware(function (Message $message, Closure $next): null {
            $message->thread()->send('Please upgrade to keep chatting.');

            return null;
        });

    postWebTurn()->assertAccepted();

    expect(collect(app(WebTranscript::class)->page(webThread(), 50)['messages'])->map(fn (array $message): array => [$message['role'], $message['content']])->all())->toBe([
        ['user', 'Hi there'],
        ['assistant', 'Please upgrade to keep chatting.'],
    ]);
});

it('shows what bot middleware sent after the prompt it let through once the chat reloads', function (): void {
    Date::setTestNow('2026-01-01 12:00:00.900000');

    Converse::agent('support', PersistentMemoryAgent::class)
        ->connection('web')
        ->middleware(function (Message $message, Closure $next): mixed {
            $message->thread()->send('Heads up: this one is on us.');

            Date::setTestNow('2026-01-01 12:00:01');

            return $next($message);
        });

    postWebTurn()->assertAccepted();

    $contents = collect(app(WebTranscript::class)->page(webThread(), 50)['messages'])->pluck('content');

    expect($contents->search('Hi there'))->toBeLessThan($contents->search('Heads up: this one is on us.'));
});

it('hands the agent the message bot middleware passed on', function (): void {
    $resolved = [];

    Converse::agent('support', function (Message $message) use (&$resolved): PersistentMemoryAgent {
        $resolved[] = $message->isMention();

        return new PersistentMemoryAgent;
    })->connection('web')
        ->middleware(fn (Message $message, Closure $next): mixed => $next($message->withMention()));

    postWebTurn()->assertAccepted();

    expect($resolved)->not->toBeEmpty()->each->toBeTrue();
});

it('runs agent bot middleware once for a command its handler answers', function (): void {
    $calls = 0;

    Converse::agent('support', PersistentMemoryAgent::class)
        ->handler(AgentCommandHandler::class)
        ->connection('web')
        ->middleware(function (BotEvent $event, Closure $next) use (&$calls): mixed {
            $calls++;

            return $next($event);
        });

    postWebTurn('/help billing')->assertAccepted();

    expect($calls)->toBe(1)
        ->and(runTextDeltas())->toBe(['/help billing', 'Command help with billing.']);

    PersistentMemoryAgent::assertNeverPrompted();
});

it('hands a reload the stored assistant parts in the order they streamed', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    postWebTurn()->assertAccepted();

    DB::table('agent_conversation_messages')->where('role', 'assistant')->update(['steps' => json_encode([
        ['reasoning' => 'Looking the user up.', 'content' => '', 'tool_calls' => [['id' => 'call-1', 'name' => 'ListUsers', 'arguments' => ['limit' => 1], 'result' => 'Taylor']]],
        ['reasoning' => '', 'content' => 'Hello!', 'tool_calls' => []],
    ])]);

    $messages = Converse::chat('support')->toArray()['messages'];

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

it('hands a reload the web searches, citations and usage the answer streamed', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    postWebTurn()->assertAccepted();

    storeWebSearchAnswer();

    $assistant = collect(Converse::chat('support')->toArray()['messages'])->firstWhere('role', 'assistant');

    expect($assistant['parts'])->toBe(webSearchAnswerParts())
        ->and($assistant['usage'])->toBe(webSearchAnswerUsage());
});

it('leaves the usage off a reloaded answer that stored none', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    postWebTurn()->assertAccepted();

    DB::table('agent_conversation_messages')->where('role', 'assistant')->update(['usage' => '[]']);

    expect(collect(Converse::chat('support')->toArray()['messages'])->firstWhere('role', 'assistant'))->not->toHaveKey('usage');
});

it('hands approval decisions to the agent even when a handler takes direct messages', function (): void {
    $bot = Converse::agent('support', PersistentMemoryAgent::class)->handler(DirectMessageHandler::class)->connection('web');
    $user = new GenericUser(['id' => 7]);
    $driver = app(BotRegistrar::class)->webConnection('support');
    $thread = webThread();
    $input = AgentUserInteraction::chat(['threadId' => 'thread-1', 'runId' => 'run-1', 'messages' => [], 'resume' => [['interruptId' => 'call-1', 'status' => 'resolved', 'payload' => ['approved' => true]]]]);

    $turn = app(WebTurnFactory::class)->make($bot, $driver->event($bot, $thread, $input, $user), $thread, $input, $user, 'run-1');

    expect($turn)->toBeInstanceOf(AgentTurn::class);
});

it('refuses an agent that forgets its conversation on its first web turn', function (Closure|string $agent): void {
    Converse::agent('support', $agent)->connection('slack', 'web');

    $this->withoutExceptionHandling();

    postWebTurn()->assertAccepted();
})->with([
    'class' => SupportAgent::class,
    'resolver' => fn (): Closure => fn (): SupportAgent => new SupportAgent,
])->throws(InvalidBotException::class, 'Bot [support] cannot bind agent ['.SupportAgent::class.'] to a web connection.');

it('answers a web turn with an agent that remembers through the trait alone', function (): void {
    TraitMemoryAgent::fake(['Hello!']);

    Converse::agent('support', TraitMemoryAgent::class)->connection('web');

    postWebTurn()->assertAccepted();

    TraitMemoryAgent::assertPrompted('Hi there');
});

it('answers a message only once, however often it is sent', function (): void {
    PersistentMemoryAgent::fake(['Hello!', 'Again!']);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    postWebTurn()->assertAccepted();

    postWebTurn()
        ->assertStatus(409)
        ->assertExactJson(['message' => 'This message was already sent.', 'threadId' => 'thread-1', 'runId' => null, 'offset' => 10]);

    expect(DB::table('agent_conversation_messages')->pluck('content')->all())->toBe(['Hi there', 'Hello!'])
        ->and(Run::query()->count())->toBe(1);
});

it('answers a message again when its earlier run did not complete', function (): void {
    PersistentMemoryAgent::fake(['Hello!', 'Again!']);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    postWebTurn()->assertAccepted();
    Run::query()->update(['status' => RunStatus::Failed]);

    postWebTurn()->assertAccepted();

    expect(Run::query()->count())->toBe(2);
});

it('builds the chat payload while Converse is faked', function (): void {
    Converse::fake();

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    expect(Converse::chat('support')->toArray()['endpoint'])->toBe('/converse/support/web');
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
        $command->thread()->send("Command {$command->name()} with {$command->text()}.");
    }
}

it('has no newest user message before the agent conversation starts', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    expect(app(WebTranscript::class)->newestUserMessageId(webThread(bot: 'support')))->toBeNull();
});
