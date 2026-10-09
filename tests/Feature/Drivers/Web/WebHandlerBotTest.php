<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Drivers\Web\HandlerTurn;
use Laravel\Converse\Enums\MessageRole;
use Laravel\Converse\Enums\MessageStatus;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Routing\EventRouter;
use Laravel\Converse\Runs\RunWriters;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Tests\Fixtures\NamedWebUser;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;
use Laravel\Converse\Tests\Fixtures\ReactionHandler;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User;

beforeEach(function (): void {
    DirectMessageHandler::$callback = null;

    $this->actingAs(new GenericUser(['id' => 7]));
});

it('claims no run when nothing on a handler bot answers the message', function (): void {
    Converse::bot('helper', ReactionHandler::class)->connection('web');

    postWebTurn('hello', 'helper')
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'Nothing on this bot answers that message.'])
        ->assertHeader('Cache-Control', 'no-store, private');

    expect(Run::query()->count())->toBe(0);
});

it('runs handler bot middleware once per message', function (): void {
    $calls = 0;

    DirectMessageHandler::$callback = fn (Message $message): SentMessage => $message->thread()->send('Hello.');

    Converse::bot('helper', DirectMessageHandler::class)
        ->connection('web')
        ->middleware(function (BotEvent $event, Closure $next) use (&$calls): mixed {
            $calls++;

            return $next($event);
        });

    postWebTurn('hello', 'helper')->assertAccepted();

    expect($calls)->toBe(1)
        ->and(threadEventTypes())->toContain('TEXT_MESSAGE_CONTENT', 'RUN_FINISHED');
});

it('answers nothing when bot middleware drops a message to a handler', function (): void {
    $answered = false;

    DirectMessageHandler::$callback = function (Message $message) use (&$answered): SentMessage {
        $answered = true;

        return $message->thread()->send('Hello.');
    };

    Converse::bot('helper', DirectMessageHandler::class)
        ->connection('web')
        ->middleware(fn (BotEvent $event, Closure $next): null => null);

    postWebTurn('hello', 'helper')->assertAccepted();

    expect($answered)->toBeFalse()
        ->and(threadEventTypes())->toBe([
            'TEXT_MESSAGE_START', 'TEXT_MESSAGE_CONTENT', 'TEXT_MESSAGE_END',
            'RUN_STARTED',
            'RUN_FINISHED',
        ]);
});

it('writes what the handler sends to the run log', function (): void {
    DirectMessageHandler::$callback = fn (Message $message): SentMessage => $message->thread()->send("Hello, you said {$message->text()}.");

    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    postWebTurn('hello', 'helper')->assertAccepted()->assertJson(['offset' => 0]);

    $log = threadEventPayloads();

    expect(collect($log)->pluck('type')->all())->toBe([
        'TEXT_MESSAGE_START', 'TEXT_MESSAGE_CONTENT', 'TEXT_MESSAGE_END',
        'RUN_STARTED',
        'TEXT_MESSAGE_START', 'TEXT_MESSAGE_CONTENT', 'TEXT_MESSAGE_END',
        'RUN_FINISHED',
    ])
        ->and($log[0])->toBe(['type' => 'TEXT_MESSAGE_START', 'messageId' => 'm1', 'role' => 'user', 'clientMessageId' => 'm1'])
        ->and($log[4])->not->toHaveKey('clientMessageId')
        ->and($log[1]['delta'])->toBe('hello')
        ->and($log[4]['role'])->toBe('assistant')
        ->and($log[5]['delta'])->toBe('Hello, you said hello.')
        ->and($log[3]['threadId'])->toBe('thread-1')
        ->and(Run::query()->sole()->status)->toBe(RunStatus::Completed);
});

it('writes every message the handler sends, in order', function (): void {
    DirectMessageHandler::$callback = function (Message $message): void {
        $message->thread()->send('One.');
        $message->thread()->send(Markdown::make('**Two.**'));
    };

    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    postWebTurn('hello', 'helper');

    expect(runTextDeltas())->toBe(['hello', 'One.', '**Two.**']);
});

it('hands the handler the name the signed in user provides', function (): void {
    $this->actingAs(new NamedWebUser(['id' => 7]));

    DirectMessageHandler::$callback = fn (Message $message): SentMessage => $message->thread()->send("Hello, {$message->user()->name()}!");

    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    postWebTurn('hello', 'helper')->assertAccepted();

    expect(runTextDeltas())->toBe(['hello', 'Hello, Test User!']);
});

it('ends a handler that throws with a masked error', function (): void {
    Exceptions::fake();

    DirectMessageHandler::$callback = fn () => throw new RuntimeException('The secret database password.');

    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    postWebTurn('hello', 'helper');

    expect(collect(threadEventPayloads())->last())->toBe(['type' => 'RUN_ERROR', 'message' => 'An error occurred.'])
        ->and(json_encode(threadEventPayloads()))->not->toContain('secret')
        ->and(Run::query()->sole()->status)->toBe(RunStatus::Failed);
});

it('stops a cancelled handler on its next message', function (): void {
    DirectMessageHandler::$callback = function (Message $message): void {
        app(RunStore::class)->finish(Run::query()->sole()->id, RunStatus::Cancelled);

        $message->thread()->send('Too late.');
    };

    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    postWebTurn('hello', 'helper');

    expect(Run::query()->sole()->status)->toBe(RunStatus::Cancelled)
        ->and(json_encode(threadEventPayloads()))->not->toContain('Too late.');
});

it('runs a queued handler turn on a worker', function (): void {
    Queue::fake();

    config()->set('converse.connections.web.execution', 'queued');

    DirectMessageHandler::$callback = fn (Message $message): SentMessage => $message->thread()->send('From the worker.');

    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    postWebTurn('hello', 'helper');

    workQueuedWebTurns();

    expect(runTextDeltas())->toBe(['hello', 'From the worker.'])
        ->and(Run::query()->sole()->status)->toBe(RunStatus::Completed);
});

it("stores the user message as processed beside the handler's reply", function (): void {
    DirectMessageHandler::$callback = fn (Message $message): SentMessage => $message->thread()->send('Hello!');

    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    postWebTurn('hello', 'helper');

    $rows = Laravel\Converse\Models\Message::query()->orderBy('id')->get();

    expect($rows->pluck('role')->all())->toBe([MessageRole::User, MessageRole::Bot])
        ->and($rows[0]->external_id)->toBe('m1')
        ->and($rows[0]->text)->toBe('hello')
        ->and($rows[0]->status)->toBe(MessageStatus::Completed)
        ->and($rows[1]->text)->toBe('Hello!');
});

it('answers a message only once, however often it is sent', function (): void {
    DirectMessageHandler::$callback = fn (Message $message): SentMessage => $message->thread()->send('Hello!');

    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    postWebTurn('hello', 'helper')->assertAccepted();

    postWebTurn('hello', 'helper')
        ->assertStatus(409)
        ->assertExactJson(['message' => 'This message was already sent.', 'threadId' => 'thread-1', 'runId' => null, 'offset' => 8]);

    expect(Laravel\Converse\Models\Message::query()->where('role', 'bot')->count())->toBe(1)
        ->and(Run::query()->live()->count())->toBe(0);
});

it('answers a stored message only once, even when its run did not complete', function (): void {
    DirectMessageHandler::$callback = fn (Message $message): SentMessage => $message->thread()->send('Hello!');

    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    postWebTurn('hello', 'helper')->assertAccepted();
    Run::query()->update(['status' => RunStatus::Failed]);

    postWebTurn('hello', 'helper')
        ->assertStatus(409)
        ->assertExactJson(['message' => 'This message was already sent.', 'threadId' => 'thread-1', 'runId' => null, 'offset' => 8]);

    expect(Run::query()->pluck('status')->all())->toBe([RunStatus::Failed, RunStatus::Failed]);
});

it('answers a new message with a new reply', function (): void {
    DirectMessageHandler::$callback = fn (Message $message): SentMessage => $message->thread()->send("Re: {$message->text()}");

    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    postWebTurn('first', 'helper');
    postWebTurn('second', 'helper', 'm2')->assertAccepted();

    expect(Laravel\Converse\Models\Message::query()->where('role', 'bot')->pluck('text')->all())->toBe(['Re: first', 'Re: second']);
});

it('keeps agent conversations out of the handler transcript', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    Converse::agent('memory', PersistentMemoryAgent::class)->connection('web');

    postWebTurn('hi', 'memory')->assertAccepted();

    expect(Laravel\Converse\Models\Message::query()->count())->toBe(0);
});

it('starts the run before the error when a handler fails before it ran', function (): void {
    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    $turn = new HandlerTurn(
        Converse::get('helper'),
        Message::make(webThread(bot: 'helper'), 'hi', new User('7'), new DateTimeImmutable)->withDirectMessage(),
        'run-1',
        app(RunWriters::class),
        app(ThreadContext::class),
        app(EventRouter::class),
        app(ConversationStore::class),
    );

    expect(collect($turn->failed(new RuntimeException('Nope.')))->pluck('type')->all())->toBe(['RUN_STARTED', 'RUN_ERROR']);
});
