<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\AgentUserInteraction\AgentUserInteraction;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Contracts\ConversationStore as AiConversationStore;
use Laravel\Ai\Contracts\PaginatesConversations;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Contracts\ResolvesPendingApprovals;
use Laravel\Ai\Contracts\VerifiesConversationOwnership;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Exceptions\ApprovalMismatchException;
use Laravel\Ai\Exceptions\StreamErrorException;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Providers\Concerns\ResumesToolApprovals;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Ai\Storage\DatabaseConversationStore as AiDatabaseConversationStore;
use Laravel\Ai\Streaming\Events\Error;
use Laravel\Ai\Streaming\Events\StreamStart;
use Laravel\Ai\Streaming\Events\ToolApprovalRequest;
use Laravel\Converse\Ai\RecordedPromptConversationStore;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Runs\RunEventWriter;
use Laravel\Converse\Runs\TurnRunner;
use Laravel\Converse\Tests\Fixtures\BasicConversationStore;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;

beforeEach(function (): void {
    $this->thread = webThread();
    app(RunStore::class)->claim($this->thread, 'run-1', 30);
});

function userRows(): Collection
{
    return DB::table('agent_conversation_messages')->where('role', 'user')->get();
}

it('records the prompt in a new conversation before the turn runs', function (): void {
    $turn = webAgentTurn(new PersistentMemoryAgent);

    $events = $turn->recordPrompt();

    $conversation = DB::table('agent_conversations')->sole();
    $prompt = userRows()->sole();

    expect($prompt->content)->toBe('Hi there')
        ->and($prompt->conversation_id)->toBe($conversation->id)
        ->and($conversation->participant_id)->toBe(7)
        ->and($conversation->title)->toBe('Hi there')
        ->and(app(ConversationStore::class)->agentConversation($this->thread))->toBe($conversation->id)
        ->and(DB::table('agent_conversation_messages')->where('role', 'assistant')->count())->toBe(0)
        ->and($events)->toBe([
            ['type' => 'TEXT_MESSAGE_START', 'messageId' => $prompt->id, 'role' => 'user'],
            ['type' => 'TEXT_MESSAGE_CONTENT', 'messageId' => $prompt->id, 'delta' => 'Hi there'],
            ['type' => 'TEXT_MESSAGE_END', 'messageId' => $prompt->id],
        ]);
});

it('stores the prompt once when the turn completes', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    $turn = webAgentTurn(new PersistentMemoryAgent);
    $runner = app(TurnRunner::class);

    $runner->recordPrompt($turn, 'run-1');
    $runner->run($turn, 'run-1', 30, 30);

    expect(userRows())->toHaveCount(1)
        ->and(DB::table('agent_conversation_messages')->where('role', 'assistant')->value('content'))->toBe('Hello!')
        ->and(app(AiConversationStore::class))->not->toBeInstanceOf(RecordedPromptConversationStore::class);
});

it('reuses an unanswered prompt when the same message is sent again', function (): void {
    webAgentTurn(new PersistentMemoryAgent)->recordPrompt();
    $events = webAgentTurn(new PersistentMemoryAgent)->recordPrompt();

    expect(userRows())->toHaveCount(1)
        ->and($events[0]['messageId'])->toBe(userRows()->sole()->id);
});

it('stores a different message as a new prompt', function (): void {
    webAgentTurn(new PersistentMemoryAgent, agentChatInput('first'))->recordPrompt();
    webAgentTurn(new PersistentMemoryAgent, agentChatInput('second'))->recordPrompt();

    expect(userRows()->pluck('content')->all())->toBe(['first', 'second']);
});

it('prompts the agent with the files it was handed and stores them with the prompt once', function (): void {
    PersistentMemoryAgent::fake(['Nice receipt.']);

    $receipt = collect([Image::fromStorage('converse/attachments/receipt.png', 'attachments')]);
    $turn = webAgentTurn(new PersistentMemoryAgent, attachments: $receipt);
    $runner = app(TurnRunner::class);

    $runner->recordPrompt($turn, 'run-1');
    $runner->run($turn, 'run-1', 30, 30);

    PersistentMemoryAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->prompt === 'Hi there' && $prompt->attachments->count() === 1);

    expect(userRows())->toHaveCount(1)
        ->and(json_decode(userRows()->sole()->attachments, true)[0]['path'])->toBe('converse/attachments/receipt.png');
});

it('stores a new prompt for a different stored file path and reuses the prompt for the same path', function (): void {
    webAgentTurn(new PersistentMemoryAgent, attachments: collect([Image::fromStorage('a.png', 'attachments')]))->recordPrompt();
    webAgentTurn(new PersistentMemoryAgent, attachments: collect([Image::fromStorage('b.png', 'attachments')]))->recordPrompt();
    webAgentTurn(new PersistentMemoryAgent, attachments: collect([Image::fromStorage('b.png', 'attachments')]))->recordPrompt();

    expect(userRows())->toHaveCount(2);
});

it('continues the conversation already mapped to the thread', function (): void {
    webAgentTurn(new PersistentMemoryAgent, agentChatInput('first'))->recordPrompt();
    webAgentTurn(new PersistentMemoryAgent, agentChatInput('second'))->recordPrompt();

    expect(DB::table('agent_conversations')->count())->toBe(1);
});

it('refuses a conversation that belongs to someone else', function (): void {
    webAgentTurn(new PersistentMemoryAgent)->recordPrompt();

    webAgentTurn(new PersistentMemoryAgent, participant: new GenericUser(['id' => 8]))->recordPrompt();
})->throws(AuthorizationException::class, 'This conversation belongs to someone else.');

it('records no prompt for a turn that resumes approvals', function (): void {
    $input = AgentUserInteraction::chat(['threadId' => 'thread-1', 'runId' => 'run-1', 'messages' => [], 'resume' => [['interruptId' => 'call-1', 'status' => 'resolved', 'payload' => ['approved' => true]]]]);

    expect(webAgentTurn(new PersistentMemoryAgent, $input)->recordPrompt())->toBeEmpty()
        ->and(userRows())->toBeEmpty();
});

it('restores the conversation store when the turn throws', function (): void {
    $store = app(AiConversationStore::class);

    $turn = webAgentTurn(new ThrowingMemoryAgent);
    $turn->recordPrompt();

    expect(fn () => $turn->run(new RunEventWriter(app(RunStore::class), 'run-1', 30)))->toThrow(RuntimeException::class)
        ->and(app(AiConversationStore::class))->toBe($store);
});

it('stores every prompt when the conversation store cannot page', function (): void {
    $store = app(AiConversationStore::class);

    app()->instance(AiConversationStore::class, new BasicConversationStore($store));

    webAgentTurn(new PersistentMemoryAgent)->recordPrompt();
    webAgentTurn(new PersistentMemoryAgent)->recordPrompt();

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

    $first = webAgentTurn(new HistoryCapturingAgent, agentChatInput('first'));
    $first->recordPrompt();
    $first->run(new RunEventWriter(app(RunStore::class), 'run-1', 30));

    app(RunStore::class)->finish('run-1', RunStatus::Completed);
    app(RunStore::class)->claim($this->thread, 'run-2', 30);

    $second = webAgentTurn(new HistoryCapturingAgent, agentChatInput('second'), runId: 'run-2');
    $second->recordPrompt();
    $second->run(new RunEventWriter(app(RunStore::class), 'run-2', 30));

    expect(HistoryCapturingAgent::$history)->toBe(['first', 'First']);
});

it('ends an approval mismatch with the error laravel/ai gives it', function (): void {
    $turn = webAgentTurn(new PersistentMemoryAgent);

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
    $turn = webAgentTurn(new ProviderErrorAgent);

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

    $turn = webAgentTurn(new PersistentMemoryAgent);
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

    $turn = webAgentTurn(new PersistentMemoryAgent);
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

    $turn = webAgentTurn(new ApprovalRecordingAgent);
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

it('names the stored messages on the run an approval finishes', function (): void {
    $turn = webAgentTurn(new PausingAgent(storesMessages: true));

    app(TurnRunner::class)->run($turn, 'run-1', 30, 30);

    expect(collect(threadEventPayloads())->last())->toMatchArray([
        'type' => 'RUN_FINISHED',
        'messageId' => 'assistant-1',
        'userMessageId' => 'user-1',
    ])->and(collect(threadEventPayloads())->last()['outcome']['interrupts'][0]['id'])->toBe('tool-1');
});

it('fails the run an approval finishes when its messages cannot be stored', function (): void {
    $turn = webAgentTurn(new PausingAgent(storesMessages: false));

    $status = app(TurnRunner::class)->run($turn, 'run-1', 30, 30);

    expect($status)->toBe(RunStatus::Failed)
        ->and(threadEventTypes())->not->toContain('RUN_FINISHED')
        ->and(collect(threadEventPayloads())->last())->toBe(['type' => 'RUN_ERROR', 'message' => 'An error occurred.']);
});

class PausingAgent extends PersistentMemoryAgent
{
    public function __construct(protected bool $storesMessages) {}

    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        return new StreamableAgentResponse('invocation-1', function () {
            yield new ToolApprovalRequest('approval-1', new Collection([new PendingApproval('tool-1', 'deleteDeployment', [])]), time());
        }, new Meta)->then(function (StreamedAgentResponse $response): void {
            throw_unless($this->storesMessages, new RuntimeException('The conversation store is down.'));

            $response->withStoredMessages('user-1', 'assistant-1');
        });
    }
}
