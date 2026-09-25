<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\AgentUserInteraction\AgentUserInteraction;
use Laravel\Ai\AgentUserInteraction\Chat;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Contracts\ConversationStore as AiConversationStore;
use Laravel\Ai\Contracts\PaginatesConversations;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Contracts\ResolvesPendingApprovals;
use Laravel\Ai\Contracts\VerifiesConversationOwnership;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Exceptions\ApprovalMismatchException;
use Laravel\Ai\Exceptions\StreamErrorException;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Providers\Concerns\ResumesToolApprovals;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Storage\DatabaseConversationStore as AiDatabaseConversationStore;
use Laravel\Ai\Streaming\Events\Error;
use Laravel\Ai\Streaming\Events\StreamStart;
use Laravel\Converse\Ai\AgentTurn;
use Laravel\Converse\Ai\RecordedPromptConversationStore;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Runs\RunEventWriter;
use Laravel\Converse\Runs\RunWriters;
use Laravel\Converse\Runs\TurnRunner;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;
use Laravel\Converse\Tests\Fixtures\SupportAgent;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

beforeEach(function (): void {
    $this->thread = new Thread('web', 'user:7', 'thread-1', directMessage: true, bot: 'support');
    $this->user = new GenericUser(['id' => 7]);
    app(RunStore::class)->claim($this->thread, 'run-1', 30);
});

function agentInput(string $text = 'Hi there', array $extra = []): Chat
{
    return AgentUserInteraction::chat([
        'threadId' => 'thread-1',
        'runId' => 'run-1',
        'messages' => [['id' => 'm1', 'role' => 'user', 'content' => $text]],
        ...$extra,
    ]);
}

function webAgentTurn(Agent $agent, Chat $input, Thread $thread, string $runId, object $participant): AgentTurn
{
    return new AgentTurn($agent, $input, $thread, $runId, $participant, app(RunWriters::class), app(ThreadContext::class));
}

function userRows(): Collection
{
    return DB::table('agent_conversation_messages')->where('role', 'user')->get();
}

it('records the prompt in a new conversation before the turn runs', function (): void {
    $turn = webAgentTurn(new PersistentMemoryAgent, agentInput(), $this->thread, 'run-1', $this->user);

    $events = $turn->recordPrompt();

    $conversation = DB::table('agent_conversations')->sole();
    $prompt = userRows()->sole();

    expect($prompt->content)->toBe('Hi there')
        ->and($prompt->conversation_id)->toBe($conversation->id)
        ->and($conversation->participant_id)->toBe(7)
        ->and($conversation->title)->toBe('Hi there')
        ->and(app(ConversationStore::class)->agentConversation('support', $this->thread))->toBe($conversation->id)
        ->and(DB::table('agent_conversation_messages')->where('role', 'assistant')->count())->toBe(0)
        ->and($events)->toBe([
            ['type' => 'TEXT_MESSAGE_START', 'messageId' => $prompt->id, 'role' => 'user'],
            ['type' => 'TEXT_MESSAGE_CONTENT', 'messageId' => $prompt->id, 'delta' => 'Hi there'],
            ['type' => 'TEXT_MESSAGE_END', 'messageId' => $prompt->id],
        ]);
});

it('stores the prompt once when the turn completes', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    $turn = webAgentTurn(new PersistentMemoryAgent, agentInput(), $this->thread, 'run-1', $this->user);
    $runner = app(TurnRunner::class);

    $runner->recordPrompt($turn, 'run-1');
    $runner->run($turn, 'run-1', 30, 30);

    expect(userRows())->toHaveCount(1)
        ->and(DB::table('agent_conversation_messages')->where('role', 'assistant')->value('content'))->toBe('Hello!')
        ->and(app(AiConversationStore::class))->not->toBeInstanceOf(RecordedPromptConversationStore::class);
});

it('reuses an unanswered prompt when the same message is sent again', function (): void {
    webAgentTurn(new PersistentMemoryAgent, agentInput(), $this->thread, 'run-1', $this->user)->recordPrompt();
    $events = webAgentTurn(new PersistentMemoryAgent, agentInput(), $this->thread, 'run-1', $this->user)->recordPrompt();

    expect(userRows())->toHaveCount(1)
        ->and($events[0]['messageId'])->toBe(userRows()->sole()->id);
});

it('stores a different message as a new prompt', function (): void {
    webAgentTurn(new PersistentMemoryAgent, agentInput('first'), $this->thread, 'run-1', $this->user)->recordPrompt();
    webAgentTurn(new PersistentMemoryAgent, agentInput('second'), $this->thread, 'run-1', $this->user)->recordPrompt();

    expect(userRows()->pluck('content')->all())->toBe(['first', 'second']);
});

it('continues the conversation already mapped to the thread', function (): void {
    webAgentTurn(new PersistentMemoryAgent, agentInput('first'), $this->thread, 'run-1', $this->user)->recordPrompt();
    webAgentTurn(new PersistentMemoryAgent, agentInput('second'), $this->thread, 'run-1', $this->user)->recordPrompt();

    expect(DB::table('agent_conversations')->count())->toBe(1);
});

it('refuses a conversation that belongs to someone else', function (): void {
    webAgentTurn(new PersistentMemoryAgent, agentInput(), $this->thread, 'run-1', $this->user)->recordPrompt();

    webAgentTurn(new PersistentMemoryAgent, agentInput(), $this->thread, 'run-1', new GenericUser(['id' => 8]))->recordPrompt();
})->throws(AuthorizationException::class, 'This conversation belongs to someone else.');

it('records nothing for an agent that does not remember conversations', function (): void {
    $events = webAgentTurn(new SupportAgent, agentInput(), $this->thread, 'run-1', $this->user)->recordPrompt();

    expect(DB::table('agent_conversations')->count())->toBe(0)
        ->and($events[1])->toMatchArray(['type' => 'TEXT_MESSAGE_CONTENT', 'delta' => 'Hi there'])
        ->and($events[0]['messageId'])->toBeString();
});

it('records no prompt for a turn that resumes approvals', function (): void {
    $input = AgentUserInteraction::chat(['threadId' => 'thread-1', 'runId' => 'run-1', 'messages' => [], 'resume' => [['interruptId' => 'call-1', 'status' => 'resolved', 'payload' => ['approved' => true]]]]);

    expect(webAgentTurn(new PersistentMemoryAgent, $input, $this->thread, 'run-1', $this->user)->recordPrompt())->toBeEmpty()
        ->and(userRows())->toBeEmpty();
});

it('restores the conversation store when the turn throws', function (): void {
    $store = app(AiConversationStore::class);

    $turn = webAgentTurn(new ThrowingMemoryAgent, agentInput(), $this->thread, 'run-1', $this->user);
    $turn->recordPrompt();

    expect(fn () => $turn->run(new RunEventWriter(app(RunStore::class), 'run-1', 30)))->toThrow(RuntimeException::class)
        ->and(app(AiConversationStore::class))->toBe($store);
});

it('stores every prompt when the conversation store cannot page', function (): void {
    $store = app(AiConversationStore::class);

    app()->instance(AiConversationStore::class, new RecordedPromptConversationStore($store, 'unused', 'unused', 'unused'));

    webAgentTurn(new PersistentMemoryAgent, agentInput(), $this->thread, 'run-1', $this->user)->recordPrompt();
    webAgentTurn(new PersistentMemoryAgent, agentInput(), $this->thread, 'run-1', $this->user)->recordPrompt();

    expect(userRows())->toHaveCount(2);
});

class ThrowingMemoryAgent extends PersistentMemoryAgent
{
    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        throw new RuntimeException('Provider down.');
    }
}

it('sends the agent its history without the prompt it recorded ahead of the turn', function (): void {
    HistoryCapturingAgent::fake(['First', 'Second']);

    $first = webAgentTurn(new HistoryCapturingAgent, agentInput('first'), $this->thread, 'run-1', $this->user);
    $first->recordPrompt();
    $first->run(new RunEventWriter(app(RunStore::class), 'run-1', 30));

    app(RunStore::class)->finish('run-1', RunStatus::Completed);
    app(RunStore::class)->claim($this->thread, 'run-2', 30);

    $second = webAgentTurn(new HistoryCapturingAgent, agentInput('second'), $this->thread, 'run-2', $this->user);
    $second->recordPrompt();
    $second->run(new RunEventWriter(app(RunStore::class), 'run-2', 30));

    expect(HistoryCapturingAgent::$history)->toBe(['first', 'First']);
});

it('ends an approval mismatch with the error laravel/ai gives it', function (): void {
    $turn = webAgentTurn(new PersistentMemoryAgent, agentInput(), $this->thread, 'run-1', $this->user);

    $events = $turn->failed(new ApprovalMismatchException('Approval decisions do not match the pending tool calls.', collect()));

    expect(collect($events)->last())->toBe(['type' => 'RUN_ERROR', 'message' => 'Approval decisions do not match the pending tool calls.', 'code' => 'approval_mismatch'])
        ->and($events[0]['type'])->toBe('RUN_STARTED');
});

class HistoryCapturingAgent extends PersistentMemoryAgent
{
    /** @var list<string> */
    public static array $history = [];

    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        static::$history = collect($this->messages())->map(fn (Message $message): string => (string) $message->content)->all();

        return parent::stream($prompt, $attachments, $provider, $model, $timeout);
    }
}

it('adds no error of its own when the provider already streamed one', function (): void {
    $turn = webAgentTurn(new ProviderErrorAgent, agentInput(), $this->thread, 'run-1', $this->user);

    expect(fn () => $turn->run(new RunEventWriter(app(RunStore::class), 'run-1', 30)))->toThrow(StreamErrorException::class)
        ->and($turn->failed(new StreamErrorException))->toBeEmpty();
});

class ProviderErrorAgent extends PersistentMemoryAgent
{
    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        return new StreamableAgentResponse('invocation-1', function () {
            yield new StreamStart('start-1', 'openai', 'gpt', time());
            yield new Error('error-1', 'overloaded', 'Overloaded.', false, time());

            throw new StreamErrorException;
        }, new Meta);
    }
}

it('leaves a conversation store bound per resolve unshared after the turn', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    $store = app(AiConversationStore::class);

    app()->bind(AiConversationStore::class, fn (): AiConversationStore => clone $store);

    $turn = webAgentTurn(new PersistentMemoryAgent, agentInput(), $this->thread, 'run-1', $this->user);
    $runner = app(TurnRunner::class);

    $runner->recordPrompt($turn, 'run-1');
    $runner->run($turn, 'run-1', 30, 30);

    expect(app(AiConversationStore::class))->not->toBe(app(AiConversationStore::class))
        ->and(app(AiConversationStore::class))->not->toBeInstanceOf(RecordedPromptConversationStore::class);
});

it('checks ownership on the full conversation store and restores it once the turn ran', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    $store = new RecordingConversationStore;

    app()->instance(AiConversationStore::class, $store);

    $turn = webAgentTurn(new PersistentMemoryAgent, agentInput(), $this->thread, 'run-1', $this->user);
    $turn->recordPrompt();

    expect($store)->toBeInstanceOf(PaginatesConversations::class)
        ->toBeInstanceOf(ResolvesPendingApprovals::class)
        ->toBeInstanceOf(VerifiesConversationOwnership::class)
        ->and($store->ownershipChecks)->toBe(1);

    $turn->run(new RunEventWriter(app(RunStore::class), 'run-1', 30));

    expect(app(AiConversationStore::class))->toBe($store)
        ->and($store->ownershipChecks)->toBe(1);
});

it('records resolved approvals on the full conversation store while the recorded prompt is swapped in', function (): void {
    $store = new RecordingConversationStore;

    app()->instance(AiConversationStore::class, $store);

    $turn = webAgentTurn(new ApprovalRecordingAgent, agentInput(), $this->thread, 'run-1', $this->user);
    $turn->recordPrompt();
    $turn->run(new RunEventWriter(app(RunStore::class), 'run-1', 30));

    expect(ApprovalRecordingAgent::$swapped)->toBeTrue()
        ->and($store->approvalResults)->toBe([[$turn->conversationId(), [['id' => 'tool-1', 'result' => 'Deployment deleted.']]]]);
});

class RecordingConversationStore extends AiDatabaseConversationStore
{
    public int $ownershipChecks = 0;

    /** @var list<array{string, array<int, mixed>}> */
    public array $approvalResults = [];

    public function conversationBelongsTo(string $conversationId, ?string $participantType, string|int|null $participantId): bool
    {
        $this->ownershipChecks++;

        return parent::conversationBelongsTo($conversationId, $participantType, $participantId);
    }

    public function storeApprovalResults(string $conversationId, array $toolResults): void
    {
        $this->approvalResults[] = [$conversationId, $toolResults];
    }
}

class ApprovalRecordingAgent extends PersistentMemoryAgent
{
    public static bool $swapped = false;

    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        static::$swapped = app(AiConversationStore::class) instanceof RecordedPromptConversationStore;

        $recorder = (new ApprovalResultRecorder)->for(new AgentPrompt(
            $this, 'Hi there', [], Mockery::mock(TextProvider::class), 'model', approvalDecisions: Decisions::from(['tool-1' => true]),
        ));

        $recorder([['id' => 'tool-1', 'result' => 'Deployment deleted.']]);

        return new StreamableAgentResponse('invocation-1', fn () => yield from [], new Meta);
    }
}

class ApprovalResultRecorder
{
    use ResumesToolApprovals;

    public function for(AgentPrompt $prompt): ?Closure
    {
        return $this->approvalResultRecorderFor($prompt, $results);
    }
}
