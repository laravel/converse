<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Drivers\Web\HandlerTurn;
use Laravel\Converse\Drivers\Web\WebTranscript;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Exceptions\AgentException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\RunWebTurn;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Models\RunEvent;
use Laravel\Converse\Runs\TurnRunner;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    $this->thread = new Thread('web', GenericUser::class.':7', 'thread-1', directMessage: true, bot: 'helper');
    $this->runs = app(RunStore::class);
});

it('starts the run before the error when a handler fails before it ran', function (): void {
    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    $turn = new HandlerTurn(Converse::registered('helper'), new Message($this->thread, 'hi', new User('7'), new DateTimeImmutable, isDirectMessage: true), 'run-1');

    expect(collect($turn->failed(new RuntimeException('Nope.')))->pluck('type')->all())->toBe(['RUN_STARTED', 'RUN_ERROR']);
});

it("knows the newest handler message is the bot's own reply", function (): void {
    DirectMessageHandler::$callback = fn (Message $message): SentMessage => $message->thread()->send('Hello!');

    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]))
        ->postJson('/converse/helper/web', ['threadId' => 'thread-1', 'messages' => [['id' => 'm1', 'role' => 'user', 'content' => 'hi']]]);

    expect(app(WebTranscript::class)->newestUserMessageId($this->thread))->toBeNull();

    DirectMessageHandler::$callback = null;
});

it('catches up on a log shorter than its last sequence', function (): void {
    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    $this->runs->claim($this->thread, 'run-1', 1, 630);
    $this->runs->append('run-1', [['type' => 'RUN_STARTED']]);
    Run::query()->whereKey('run-1')->update(['last_sequence' => 5]);

    $stream = $this->actingAs(new GenericUser(['id' => 7]))->get('/converse/helper/web/thread-1/stream?run=run-1&follow=0')->streamedContent();

    expect($stream)->toContain('id: 1')->toContain('"tail":5');
});

it('ends a queued run with an error when its turn cannot be built', function (): void {
    Exceptions::fake();

    Converse::agent('helper', fn (): stdClass => new stdClass)->connection('web');

    $this->runs->claim($this->thread, 'run-1', 1, 630, RunStatus::Queued);

    $job = new RunWebTurn(
        bot: 'helper',
        thread: $this->thread,
        runId: 'run-1',
        input: ['messages' => [['id' => 'm1', 'role' => 'user', 'content' => 'hi']]],
        participant: new GenericUser(['id' => 7]),
        timeout: 600,
    );

    expect(fn () => app()->call($job->handle(...)))->toThrow(AgentException::class)
        ->and($this->runs->status('run-1'))->toBe(RunStatus::Queued);

    $job->failed(new AgentException('The worker gave up.'));

    expect($this->runs->status('run-1'))->toBe(RunStatus::Failed)
        ->and(RunEvent::query()->pluck('payload')->last())->toBe(['type' => 'RUN_ERROR', 'message' => 'An error occurred.']);
});

it('leaves a finished run alone when it is abandoned', function (): void {
    $this->runs->claim($this->thread, 'run-1', 1, 630);
    $this->runs->finish('run-1', RunStatus::Completed);

    app(TurnRunner::class)->abandon('run-1');

    expect($this->runs->status('run-1'))->toBe(RunStatus::Completed)
        ->and(RunEvent::query()->count())->toBe(0);
});
