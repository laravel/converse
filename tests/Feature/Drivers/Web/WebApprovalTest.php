<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Contracts\ConversationStore as AiConversationStore;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Storage\DatabaseConversationStore as AiDatabaseConversationStore;
use Laravel\Converse\Ai\AgentParticipant;
use Laravel\Converse\Ai\RecordedPromptConversationStore;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Models\ThreadEvent;
use Laravel\Converse\Tests\Fixtures\ApprovalAgent;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;

beforeEach(function (): void {
    Converse::agent('support', WebApprovalAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]));
});

/**
 * @param  list<string>  $pending
 */
function pausedOn(array $pending): void
{
    app()->instance(AiConversationStore::class, new class($pending) extends AiDatabaseConversationStore
    {
        /**
         * @param  list<string>  $pending
         */
        public function __construct(protected array $ids)
        {
            parent::__construct();
        }

        public function pendingApprovalsFor(string $conversationId): array
        {
            return array_map(fn (string $id): PendingApproval => new PendingApproval($id, 'deleteDeployment', []), $this->ids);
        }
    });
}

function storePausedToolCall(): void
{
    DB::table('agent_conversation_messages')->insert([
        'id' => (string) Str::uuid7(),
        'conversation_id' => DB::table('agent_conversations')->value('id'),
        'agent' => WebApprovalAgent::class,
        'role' => 'assistant',
        'content' => '',
        'attachments' => '[]',
        'steps' => json_encode([['content' => '', 'tool_calls' => [[
            'id' => 'tool-1',
            'name' => 'deleteDeployment',
            'arguments' => ['deployment' => 'production'],
            'approval_reason' => 'Deletes the production deployment.',
        ]]]]),
        'usage' => '{}',
        'meta' => '{}',
        'status' => 'paused',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function decide(string $interruptId, bool $approved = true, string $bot = 'support'): TestResponse
{
    return test()->postJson("/converse/{$bot}/web", [
        'threadId' => 'thread-1',
        'messages' => [],
        'resume' => [['interruptId' => $interruptId, 'status' => 'resolved', 'payload' => ['approved' => $approved]]],
    ]);
}

it('resumes the paused turn with the decision', function (): void {
    pausedOn(['tool-1']);
    postWebTurn('delete it')->assertAccepted();

    decide('tool-1')->assertAccepted();

    expect(json_encode(threadEventPayloads()))->toContain('Deployment deleted.')
        ->and(Run::query()->count())->toBe(2);
});

it('hands the agent closure the sender as the participant when a decision resumes the turn', function (): void {
    $participants = [];

    Converse::agent('assistant', function (object $participant) use (&$participants): WebApprovalAgent {
        $participants[] = $participant;

        return new WebApprovalAgent;
    })->connection('web');

    pausedOn(['tool-1']);
    postWebTurn('delete it', 'assistant')->assertAccepted();

    $beforeDecision = count($participants);

    decide('tool-1', bot: 'assistant')->assertAccepted();

    expect(count($participants))->toBeGreaterThan($beforeDecision)
        ->and(collect($participants)->map(fn (GenericUser $user): int => $user->getAuthIdentifier())->unique()->all())->toBe([7])
        ->and(json_encode(threadEventPayloads()))->toContain('Deployment deleted.');
});

it("resumes a visitor's paused turn", function (): void {
    $this->app['auth']->forgetGuards();

    config()->set('converse.connections.web.middleware', ['web']);
    config()->set('converse.connections.web.guests', true);

    reregisterWebRoutes();

    pausedOn(['tool-1']);
    postWebTurn('delete it')->assertAccepted();

    decide('tool-1')->assertAccepted();

    expect(json_encode(threadEventPayloads()))->toContain('Deployment deleted.')
        ->and(DB::table('agent_conversations')->sole()->participant_type)->toBe(AgentParticipant::class);
});

it('refuses a decision the conversation is not paused on', function (array $pending, string $interruptId): void {
    pausedOn($pending);
    postWebTurn('delete it')->assertAccepted();

    decide($interruptId)
        ->assertStatus(409)
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson([
            'message' => 'Approval decisions do not match the pending tool calls.',
            'code' => 'approval_mismatch',
            'approvals' => array_map(fn (string $id): array => ['id' => $id, 'tool' => 'deleteDeployment', 'arguments' => [], 'reason' => null], $pending),
        ]);

    expect(Run::query()->count())->toBe(1);
})->with([
    'already decided' => [[], 'tool-1'],
    'unknown tool call' => [['tool-1'], 'tool-9'],
    'wildcard only' => [['tool-1'], '*'],
    'partial decision' => [['tool-1', 'tool-2'], 'tool-1'],
]);

it('hands a mismatched decision the approvals still pending', function (): void {
    postWebTurn('delete it')->assertAccepted();

    storePausedToolCall();

    decide('tool-9')
        ->assertStatus(409)
        ->assertExactJson([
            'message' => 'Approval decisions do not match the pending tool calls.',
            'code' => 'approval_mismatch',
            'approvals' => [[
                'id' => 'tool-1',
                'tool' => 'deleteDeployment',
                'arguments' => ['deployment' => 'production'],
                'reason' => 'Deletes the production deployment.',
            ]],
        ]);
});

it('hands a reloaded chat the approvals it is paused on', function (): void {
    postWebTurn('delete it')->assertAccepted();
    storePausedToolCall();

    expect(Converse::chat('support')->toArray()['interrupts'][0])->toMatchArray(['id' => 'tool-1', 'reason' => 'approval_required', 'toolCallId' => 'tool-1']);

    ThreadEvent::query()->delete();

    $frames = streamFrames($this->get('/converse/support/web/thread-1/stream?offset=0&follow=0'));

    expect($frames->first()['type'])->toBe('MESSAGES_SNAPSHOT')
        ->and($frames)->toHaveCount(2)
        ->and($frames->last())->toMatchArray(['type' => 'RUN_FINISHED', 'threadId' => 'thread-1'])
        ->and($frames->last()['outcome']['type'])->toBe('interrupt')
        ->and($frames->last()['outcome']['interrupts'][0])->toMatchArray(['id' => 'tool-1', 'reason' => 'approval_required', 'toolCallId' => 'tool-1']);
});

it('tells a decision sent while the resumed turn still runs to rejoin it', function (): void {
    pausedOn(['tool-1']);
    postWebTurn('delete it')->assertAccepted();

    $thread = webThread();
    app(RunStore::class)->claim($thread, 'live-run', 30);

    decide('tool-1')
        ->assertStatus(409)
        ->assertJson(['runId' => 'live-run']);
});

it('refuses a decision on a thread without a conversation', function (): void {
    pausedOn(['tool-1']);

    decide('tool-1')->assertStatus(409);

    expect(Run::query()->count())->toBe(0);
});

it('leaves the decision to laravel/ai when the store cannot tell what is pending', function (): void {
    app()->instance(AiConversationStore::class, new RecordedPromptConversationStore(app(AiConversationStore::class), 'unused', 'unused', 'unused'));

    postWebTurn('delete it')->assertAccepted();

    decide('tool-1')->assertAccepted();
});

it('refuses a decision sent to a handler bot', function (): void {
    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    decide('tool-1', bot: 'helper')->assertUnprocessable();
});

it('offers approvals and retry only for agent bots', function (): void {
    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    expect(Converse::chat('support')->toArray()['capabilities'])->toBe(['streaming' => true, 'approvals' => true, 'retry' => true])
        ->and(Converse::chat('helper')->toArray()['capabilities'])->toBe(['streaming' => true]);
});

class WebApprovalAgent extends ApprovalAgent
{
    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        $decisions = $prompt instanceof AgentInput ? $prompt->decisions() : null;

        return parent::stream($decisions ?? $prompt, $attachments, $provider, $model, $timeout);
    }
}
