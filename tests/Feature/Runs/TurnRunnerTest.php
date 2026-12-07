<?php

declare(strict_types=1);
use Illuminate\Support\Facades\Exceptions;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Exceptions\StreamErrorException;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Contracts\Turn;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Models\ThreadEvent;
use Laravel\Converse\Runs\RunEventWriter;
use Laravel\Converse\Runs\TurnRunner;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;
use Laravel\Converse\ThreadEventRange;

beforeEach(function (): void {
    $this->runs = app(RunStore::class);
    $this->runs->claim(webThread(), 'run-1', 30);
    $this->runner = app(TurnRunner::class);
});

function turnThatRuns(Closure $run): Turn
{
    return new class($run) implements Turn
    {
        public function __construct(protected Closure $callback) {}

        public function recordPrompt(): array
        {
            return [];
        }

        public function promptMessageId(): ?string
        {
            return null;
        }

        public function failed(Throwable $exception): array
        {
            return [['type' => 'RUN_STARTED'], ['type' => 'RUN_ERROR', 'message' => 'An error occurred.']];
        }

        public function run(RunEventWriter $events): void
        {
            ($this->callback)($events);
        }
    };
}

it('runs an agent turn into the log and completes the run', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    $turn = webAgentTurn(new PersistentMemoryAgent);

    expect($this->runner->run($turn, 'run-1', 30))->toBe(RunStatus::Completed)
        ->and($this->runs->status('run-1'))->toBe(RunStatus::Completed)
        ->and(threadEventTypes()[0])->toBe('RUN_STARTED')
        ->and(threadEventTypes())->toContain('TEXT_MESSAGE_CONTENT')
        ->and(collect(threadEventTypes())->last())->toBe('RUN_FINISHED');
});

it('ends a turn that throws midway with a masked error and fails the run', function (): void {
    Exceptions::fake();

    $turn = webAgentTurn(new ThrowingAgent);

    expect($this->runner->run($turn, 'run-1', 30))->toBe(RunStatus::Failed)
        ->and($this->runs->status('run-1'))->toBe(RunStatus::Failed)
        ->and(collect(threadEventTypes())->last())->toBe('RUN_ERROR')
        ->and(threadEventTypes())->toContain('TEXT_MESSAGE_CONTENT')
        ->and(ThreadEvent::query()->get()->pluck('payload')->toJson())->toContain('An error occurred.')->not->toContain('Database password');

    Exceptions::assertReported(RuntimeException::class);
});

it('starts the run before the error when a turn throws before writing anything', function (): void {
    Exceptions::fake();

    $status = $this->runner->run(turnThatRuns(fn (): never => throw new RuntimeException('Nope.')), 'run-1', 30);

    expect($status)->toBe(RunStatus::Failed)
        ->and(threadEventTypes())->toBe(['RUN_STARTED', 'RUN_ERROR']);
});

it('adds no second error when the turn already ended the run', function (): void {
    $status = $this->runner->run(turnThatRuns(function (RunEventWriter $events): void {
        $events->write(['type' => 'RUN_STARTED']);
        $events->write(['type' => 'RUN_ERROR', 'message' => 'The provider failed.']);

        throw new StreamErrorException;
    }), 'run-1', 30);

    expect($status)->toBe(RunStatus::Failed)
        ->and(threadEventTypes())->toBe(['RUN_STARTED', 'RUN_ERROR']);
});

it('does not report a provider error, which already reached the user', function (): void {
    Exceptions::fake();

    $this->runner->run(turnThatRuns(fn (): never => throw new StreamErrorException), 'run-1', 30);

    Exceptions::assertNothingReported();
});

it('leaves a run alone when something else ended it', function (): void {
    $status = $this->runner->run(turnThatRuns(function (RunEventWriter $events): void {
        $this->runs->finish('run-1', RunStatus::Cancelled);

        $events->write(['type' => 'RUN_STARTED']);
    }), 'run-1', 30);

    expect($status)->toBe(RunStatus::Cancelled)
        ->and(threadEventTypes())->toBeEmpty();
});

it('ends a turn that runs past its timeout with an error', function (): void {
    $status = $this->runner->run(turnThatRuns(function (RunEventWriter $events): void {
        $events->write(['type' => 'RUN_STARTED']);

        $this->travel(31)->seconds();

        $events->write(['type' => 'TEXT_MESSAGE_START', 'messageId' => 'a1', 'role' => 'assistant']);
    }), 'run-1', 30);

    expect($status)->toBe(RunStatus::Failed)
        ->and(threadEventTypes())->toBe(['RUN_STARTED', 'RUN_ERROR']);
});

it('stays quiet when the run ends while it writes the error', function (): void {
    Exceptions::fake();

    $status = $this->runner->run(turnThatRuns(function (): void {
        $this->runs->finish('run-1', RunStatus::Cancelled);

        throw new RuntimeException('Nope.');
    }), 'run-1', 30);

    expect($status)->toBe(RunStatus::Cancelled)
        ->and($this->runs->status('run-1'))->toBe(RunStatus::Cancelled);
});

it('batches deltas and writes every other event at once', function (): void {
    $this->freezeTime();

    $events = new RunEventWriter($this->runs, 'run-1');

    $events->write(['type' => 'RUN_STARTED']);
    expect(ThreadEvent::query()->count())->toBe(1);

    $events->write(['type' => 'TEXT_MESSAGE_CONTENT', 'delta' => 'Hel']);
    $events->write(['type' => 'TEXT_MESSAGE_CONTENT', 'delta' => 'lo']);
    expect(ThreadEvent::query()->count())->toBe(1);

    $events->write(['type' => 'TEXT_MESSAGE_END']);
    expect(threadEventTypes())->toBe(['RUN_STARTED', 'TEXT_MESSAGE_CONTENT', 'TEXT_MESSAGE_CONTENT', 'TEXT_MESSAGE_END']);

    $events->flush();
    expect(ThreadEvent::query()->count())->toBe(4);
});

it('writes a batch once it holds enough deltas, bytes or time', function (string $limit): void {
    $this->freezeTime();

    $events = new RunEventWriter($this->runs, 'run-1');

    match ($limit) {
        'events' => collect(range(1, 32))->each(fn () => $events->write(['type' => 'TOOL_CALL_ARGS', 'delta' => 'x'])),
        'bytes' => $events->write(['type' => 'REASONING_MESSAGE_CONTENT', 'delta' => str_repeat('x', 32768)]),
        'time' => $events->write(['type' => 'TEXT_MESSAGE_CONTENT', 'delta' => 'a']),
    };

    if ($limit === 'time') {
        $this->travel(150)->milliseconds();

        $events->write(['type' => 'TEXT_MESSAGE_CONTENT', 'delta' => 'b']);
    }

    expect(ThreadEvent::query()->count())->toBeGreaterThan(0);
})->with(['events', 'bytes', 'time']);

it('writes each delta of a slow provider without waiting for a full batch', function (): void {
    $this->freezeTime();

    $events = new RunEventWriter($this->runs, 'run-1');

    $events->write(['type' => 'TEXT_MESSAGE_CONTENT', 'delta' => 'a']);
    expect(ThreadEvent::query()->count())->toBe(0);

    collect(range(1, 3))->each(function () use ($events): void {
        $this->travel(200)->milliseconds();

        $events->write(['type' => 'TEXT_MESSAGE_CONTENT', 'delta' => 'b']);
    });

    expect(ThreadEvent::query()->count())->toBe(4);
});

it('keeps batching deltas written within the age window', function (): void {
    $this->freezeTime();

    $events = new RunEventWriter($this->runs, 'run-1');

    collect(range(1, 5))->each(function () use ($events): void {
        $events->write(['type' => 'TEXT_MESSAGE_CONTENT', 'delta' => 'a']);

        $this->travel(20)->milliseconds();
    });

    expect(ThreadEvent::query()->count())->toBe(0);

    $this->travel(50)->milliseconds();
    $events->write(['type' => 'TEXT_MESSAGE_CONTENT', 'delta' => 'b']);

    expect(ThreadEvent::query()->count())->toBe(6);
});

class ThrowingAgent extends PersistentMemoryAgent
{
    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        return new StreamableAgentResponse('invocation-1', function () {
            yield new TextDelta('delta-1', 'message-1', 'Hel', time());

            throw new RuntimeException('Database password leaked in this message.');
        }, new Meta);
    }
}

it('writes the prompt events a turn begins with to the log', function (): void {
    $turn = turnThatRuns(fn (): null => null);

    expect($this->runner->recordPrompt($turn, 'run-1'))->toEqual(new ThreadEventRange(0, 0));
});

it('does not run a turn whose run already finished', function (): void {
    $this->runs->finish('run-1', RunStatus::Cancelled);

    $ran = false;

    $status = $this->runner->run(turnThatRuns(function () use (&$ran): void {
        $ran = true;
    }), 'run-1', 30);

    expect($status)->toBe(RunStatus::Failed)
        ->and($ran)->toBeFalse()
        ->and($this->runs->status('run-1'))->toBe(RunStatus::Cancelled);
});

it('leaves a finished run alone when it is abandoned', function (): void {
    $this->runs->finish('run-1', RunStatus::Completed);

    $this->runner->abandon('run-1');

    expect($this->runs->status('run-1'))->toBe(RunStatus::Completed)
        ->and(ThreadEvent::query()->count())->toBe(0);
});
