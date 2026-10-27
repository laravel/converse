<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Contracts\ConversationStore as AiConversationStore;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Storage\DatabaseConversationStore as AiDatabaseConversationStore;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Events\WebApprovalRequested;
use Laravel\Converse\Events\WebApprovalResolved;
use Laravel\Converse\Events\WebTurnAccepted;
use Laravel\Converse\Events\WebTurnFinished;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Runs\TurnEvents;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\ApprovalAgent;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;
use Laravel\Converse\Thread;

beforeEach(function (): void {
    $this->events = collect();

    Event::listen([WebTurnAccepted::class, WebTurnFinished::class, WebApprovalRequested::class, WebApprovalResolved::class], fn (object $event) => $this->events->push($event));

    DirectMessageHandler::$callback = fn (Message $message): SentMessage => $message->thread()->send('Hello back');

    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]));
});

function webEventsPausedOnApproval(): void
{
    Converse::agent('support', WebEventsApprovalAgent::class)->connection('web');

    app()->instance(AiConversationStore::class, new class extends AiDatabaseConversationStore
    {
        public function pendingApprovalsFor(string $conversationId): array
        {
            return [new PendingApproval('tool-1', 'deleteDeployment', [])];
        }
    });
}

function webEventsDecide(bool $approved = true): TestResponse
{
    return test()->postJson('/converse/support/web', [
        'threadId' => 'thread-1',
        'messages' => [],
        'resume' => [['interruptId' => 'tool-1', 'status' => 'resolved', 'payload' => ['approved' => $approved]]],
    ]);
}

it('announces a web turn when it is accepted and again when it finishes', function (): void {
    $runId = postWebTurn('hello', 'helper')->assertAccepted()->json('runId');

    [$accepted, $finished] = $this->events;

    expect($this->events->map(fn (object $event): string => $event::class)->all())->toBe([WebTurnAccepted::class, WebTurnFinished::class])
        ->and($accepted->thread()->id())->toBe('thread-1')
        ->and($accepted->runId())->toBe($runId)
        ->and($accepted->isFirstTurn())->toBeTrue()
        ->and($finished->thread()->id())->toBe('thread-1')
        ->and($finished->thread()->bot())->toBe('helper')
        ->and($finished->runId())->toBe($runId)
        ->and($finished->status())->toBe(RunStatus::Completed);
});

it('marks only the first turn on a thread', function (): void {
    postWebTurn('hello', 'helper', 'm1')->assertAccepted();
    postWebTurn('again', 'helper', 'm2')->assertAccepted();

    expect($this->events->whereInstanceOf(WebTurnAccepted::class)->map->isFirstTurn()->values()->all())->toBe([true, false]);
});

it('announces a turn that bot middleware answers itself', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)
        ->connection('web')
        ->middleware(function (Message $message, Closure $next): null {
            $message->thread()->send('Please upgrade to keep chatting.');

            return null;
        });

    postWebTurn()->assertAccepted();

    expect($this->events->map(fn (object $event): string => $event::class)->all())->toBe([WebTurnAccepted::class, WebTurnFinished::class])
        ->and($this->events->last()->status())->toBe(RunStatus::Completed);
});

it('announces nothing for a message the server refuses', function (): void {
    postWebTurn('hello', 'helper', 'm1')->assertAccepted();
    postWebTurn('hello', 'helper', 'm1')->assertConflict();

    expect($this->events->whereInstanceOf(WebTurnAccepted::class))->toHaveCount(1)
        ->and($this->events->whereInstanceOf(WebTurnFinished::class))->toHaveCount(1);
});

it('announces a cancelled turn as finished once', function (): void {
    $runs = app(RunStore::class);
    $runs->claim(webThread(bot: 'helper'), 'run-1', 60);

    $runs->cancel('run-1', TurnEvents::cancelled('thread-1', 'run-1'));
    $runs->finish('run-1', RunStatus::Failed);

    expect($this->events)->toHaveCount(1)
        ->and($this->events->sole()->status())->toBe(RunStatus::Cancelled)
        ->and($this->events->sole()->runId())->toBe('run-1');
});

it('announces an expired turn as failed once something reads the thread', function (): void {
    $runs = app(RunStore::class);
    $runs->claim(webThread(bot: 'helper'), 'run-1', 1);

    $this->travel(5)->seconds();

    expect($this->events)->toBeEmpty();

    $runs->liveRun(webThread(bot: 'helper'));

    expect($this->events->sole()->status())->toBe(RunStatus::Failed);
});

it('announces a finish only once its transaction commits', function (): void {
    $runs = app(RunStore::class);
    $runs->claim(webThread(bot: 'helper'), 'run-1', 60);

    rescue(fn () => DB::transaction(function () use ($runs): void {
        $runs->finish('run-1', RunStatus::Completed);

        throw new RuntimeException('Rolled back.');
    }), report: false);

    expect($this->events)->toBeEmpty();

    DB::transaction(function () use ($runs): void {
        $runs->finish('run-1', RunStatus::Completed);

        expect($this->events)->toBeEmpty();
    });

    expect($this->events->sole()->status())->toBe(RunStatus::Completed);
});

it('announces an accepted turn at once, even inside a transaction, and its finish after the commit', function (): void {
    DB::transaction(function (): void {
        postWebTurn('hello', 'helper')->assertAccepted();

        expect($this->events->map(fn (object $event): string => $event::class)->all())->toBe([WebTurnAccepted::class]);
    });

    expect($this->events->map(fn (object $event): string => $event::class)->all())->toBe([WebTurnAccepted::class, WebTurnFinished::class]);
});

it('hands listeners the model that owns the thread', function (): void {
    Schema::create('web_event_users', fn (Blueprint $table) => $table->id());

    $user = WebEventsUser::query()->create();

    $this->actingAs($user);

    postWebTurn('hello', 'helper')->assertAccepted();

    expect($this->events)->toHaveCount(2)
        ->and($this->events->every(fn (object $event): bool => $event->owner()?->is($user) === true))->toBeTrue();
});

it('hands listeners no owner for a guest or an owner that is not a model', function (Thread $thread): void {
    expect(new WebTurnAccepted($thread, 'run-1', true)->owner())->toBeNull();
})->with([
    'guest' => [new Thread('web', 'session:01a1b2c3', 'thread-1', directMessage: true, bot: 'support')],
    'generic user' => [new Thread('web', GenericUser::class.':7', 'thread-1', directMessage: true, bot: 'support')],
]);

it('announces the approvals a web turn paused on before the turn finishes', function (): void {
    Converse::agent('support', WebEventsApprovalAgent::class)->connection('web');

    $runId = postWebTurn('delete it')->assertAccepted()->json('runId');

    $requested = $this->events->get(1);

    expect($this->events->map(fn (object $event): string => $event::class)->all())->toBe([WebTurnAccepted::class, WebApprovalRequested::class, WebTurnFinished::class])
        ->and($requested->runId())->toBe($runId)
        ->and($requested->thread()->id())->toBe('thread-1')
        ->and(collect($requested->approvals())->map(fn (PendingApproval $approval): string => $approval->id)->all())->toBe(['tool-1']);
});

it('takes the approvals from the turn itself rather than from what the conversation store reports later', function (): void {
    Converse::agent('support', WebEventsApprovalAgent::class)->connection('web');

    app()->instance(AiConversationStore::class, new class extends AiDatabaseConversationStore
    {
        public function pendingApprovalsFor(string $conversationId): array
        {
            return [new PendingApproval('tool-from-another-turn', 'deploy', [])];
        }
    });

    postWebTurn('delete it')->assertAccepted();

    expect(collect($this->events->whereInstanceOf(WebApprovalRequested::class)->sole()->approvals())->map(fn (PendingApproval $approval): string => $approval->id)->all())->toBe(['tool-1']);
});

it('announces the decision a browser sends before the turn it resumes', function (bool $approved): void {
    webEventsPausedOnApproval();
    postWebTurn('delete it')->assertAccepted();
    $this->events = collect();

    $runId = webEventsDecide($approved)->assertAccepted()->json('runId');

    $resolved = $this->events->first();

    expect($this->events->take(2)->map(fn (object $event): string => $event::class)->all())->toBe([WebApprovalResolved::class, WebTurnAccepted::class])
        ->and($resolved->runId())->toBe($runId)
        ->and(collect($resolved->approvals())->map(fn (PendingApproval $approval): string => $approval->tool)->all())->toBe(['deleteDeployment'])
        ->and($resolved->decisionFor('tool-1')?->isApproved())->toBe($approved)
        ->and(array_keys($resolved->decisions()->all()))->toBe(['tool-1'])
        ->and($this->events->get(1)->isFirstTurn())->toBeFalse();
})->with(['approved' => true, 'rejected' => false]);

it('announces no decision for a turn without one', function (): void {
    webEventsPausedOnApproval();

    postWebTurn('delete it')->assertAccepted();

    expect($this->events->whereInstanceOf(WebApprovalResolved::class))->toBeEmpty();
});

class WebEventsApprovalAgent extends ApprovalAgent
{
    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        $decisions = $prompt instanceof AgentInput ? $prompt->decisions() : null;

        return parent::stream($decisions ?? $prompt, $attachments, $provider, $model, $timeout);
    }
}

class WebEventsUser extends Authenticatable
{
    public $timestamps = false;

    protected $table = 'web_event_users';
}
