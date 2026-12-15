<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Lang;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Events\ToolApprovalRequest;
use Laravel\Converse\Ai\AgentParticipant;
use Laravel\Converse\Ai\AgentRunner;
use Laravel\Converse\Approval;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Enums\MessageStatus;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\DeliverActionCallback;
use Laravel\Converse\Jobs\ProcessPendingMessages;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Routing\CallbackRegistry;
use Laravel\Converse\Tests\Fixtures\ApprovalAgent;
use Laravel\Converse\Tests\Fixtures\MemoryAgent;
use Laravel\Converse\Tests\Fixtures\SupportAgent;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User;

beforeEach(function (): void {
    config()->set('converse.callbacks.signing_secret', 'callback-secret');
    MemoryAgent::$started = 0;
    MemoryAgent::$continued = [];
    MemoryAgent::$participants = [];
    MemoryAgent::$prompts = [];
    MemoryAgent::$tools = [];
    $this->converse = Converse::fake();
});

it('requests approval and resumes it for the original user', function (): void {
    Converse::agent('support', ApprovalAgent::class)->connection('telegram');

    Converse::incoming('support', Message::make(
        new Thread('telegram', 'C1', 'T1'),
        'hello',
        new User('U1'),
        new DateTimeImmutable,
    )->withDirectMessage());

    $card = $this->converse->sent()[0]['content'];

    expect($card)->toBeInstanceOf(Card::class);
    $actions = $card->children()[1];

    expect($actions)->toBeInstanceOf(Actions::class)
        ->and($this->converse->approvals()[0]['approval']->token())->toBe($actions->children()[0]->value())
        ->and($this->converse->approvals()[0]['approval']->tools()->map->name()->all())->toBe(['deleteDeployment']);

    Converse::incoming('support', new Action(
        thread: new Thread('telegram', 'C1', 'T1'),
        actionId: Approval::APPROVE_ACTION,
        user: new User('U1'),
        value: $actions->children()[0]->value(),
    ));

    $this->converse->assertSent('Deployment deleted.');

    expect($this->converse->edited())->toHaveCount(1)
        ->and($this->converse->edited()[0]['content'])->toBeInstanceOf(Card::class)
        ->and($this->converse->edited()[0]['content']->title())->toBe('Approved tool request')
        ->and($this->converse->decisions()[0]['message_id'])->toBe($this->converse->edited()[0]['message_id'])
        ->and($this->converse->decisions()[0]['decisions'])->toBe(['tool-1' => true])
        ->and(MemoryAgent::$participants)->toHaveCount(2)
        ->and(MemoryAgent::$participants[0])->toBeInstanceOf(AgentParticipant::class)
        ->and(MemoryAgent::$participants[1]->id)->toBe(MemoryAgent::$participants[0]->id);
});

it('keeps the posted approval request on retry without running the agent twice', function (): void {
    $thread = new Thread('telegram', 'C1', 'T1');

    Converse::agent('support', ApprovalAgent::class)->connection('telegram');

    Converse::incoming('support', Message::make($thread, 'hello', new User('U1'), new DateTimeImmutable)->withDirectMessage()->withId('M1'));

    MessageModel::query()->where('role', 'user')->update(['status' => MessageStatus::Pending]);

    new ProcessPendingMessages($thread->withBot('support'))->handle(app(ConcurrencyManager::class));

    expect(MemoryAgent::$started)->toBe(1)
        ->and(MemoryAgent::$continued)->toBeEmpty()
        ->and($this->converse->approvals())->toHaveCount(1)
        ->and(app(ConversationStore::class)->meta($thread->withBot('support')))->not->toHaveKey('agent_delivery')
        ->and(app(ConversationStore::class)->pendingApproval($thread->withBot('support')))->toBe($this->converse->approvals()[0]['approval']->token());
});

it('requests a paused turn on retry when its approval request was never posted', function (): void {
    $thread = new Thread('telegram', 'C1', 'T1');
    $store = app(ConversationStore::class);

    Converse::agent('support', ApprovalAgent::class)->connection('telegram');

    Converse::incoming('support', Message::make($thread, 'hello', new User('U1'), new DateTimeImmutable)->withDirectMessage()->withId('M1'));

    $token = $this->converse->approvals()[0]['approval']->token();
    $store->consumeApproval($thread->withBot('support'), $token, 'U1');
    $store->putMeta($thread->withBot('support'), 'agent_delivery', [
        ...$store->meta($thread->withBot('support'))['agent_delivery'],
        'approvals' => $this->converse->approvals()[0]['approval']->tools()->toArray(),
    ]);

    MessageModel::query()->where('role', 'user')->update(['status' => MessageStatus::Pending]);

    new ProcessPendingMessages($thread->withBot('support'))->handle(app(ConcurrencyManager::class));

    expect(MemoryAgent::$started)->toBe(1)
        ->and($this->converse->approvals())->toHaveCount(2)
        ->and($this->converse->approvals()[1]['approval']->tools()->map->name()->all())->toBe(['deleteDeployment'])
        ->and($store->meta($thread->withBot('support')))->not->toHaveKey('agent_delivery')
        ->and($store->pendingApproval($thread->withBot('support')))->toBe($this->converse->approvals()[1]['approval']->token());
});

it('acknowledges a rejection that the agent leaves unexplained', function (): void {
    Converse::agent('support', SilentApprovalAgent::class)->connection('telegram');

    Converse::incoming('support', Message::make(
        new Thread('telegram', 'C1', 'T1'),
        'hello',
        new User('U1'),
        new DateTimeImmutable,
    )->withDirectMessage());

    Converse::incoming('support', new Action(
        thread: new Thread('telegram', 'C1', 'T1'),
        actionId: Approval::REJECT_ACTION,
        user: new User('U1'),
        value: $this->converse->sent()[0]['content']->children()[1]->children()[0]->value(),
    ));

    $this->converse->assertSent(AgentRunner::REJECTED);

    expect($this->converse->edited()[0]['content']->title())->toBe('Rejected tool request')
        ->and($this->converse->statuses()->last()['status'])->toBe(ThreadStatus::Idle);
});

it('uses the application translations for approvals', function (): void {
    Lang::addJsonPath(__DIR__.'/../../Fixtures/lang');

    app()->setLocale('pt_BR');

    Converse::agent('support', SilentApprovalAgent::class)->connection('telegram');

    Converse::incoming('support', Message::make(
        new Thread('telegram', 'C1', 'T1'),
        'olá',
        new User('U1'),
        new DateTimeImmutable,
    )->withDirectMessage());

    $card = $this->converse->sent()[0]['content'];
    [$approve, $reject] = $card->children()[1]->children();

    Converse::incoming('support', new Action(
        thread: new Thread('telegram', 'C1', 'T1'),
        actionId: Approval::REJECT_ACTION,
        user: new User('U1'),
        value: $reject->value(),
    ));

    $this->converse->assertSent('A ferramenta foi rejeitada e não foi executada.');

    expect($card->title())->toBe('Aprovação necessária')
        ->and($approve->label())->toBe('Aprovar')
        ->and($reject->label())->toBe('Rejeitar')
        ->and($card->children()[0]->fallbackText())->toStartWith('Tool: ')
        ->and($this->converse->edited()[0]['content']->title())->toBe('Ferramenta rejeitada');
});

class SilentApprovalAgent extends ApprovalAgent
{
    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        return $prompt instanceof Decisions
            ? new StreamableAgentResponse('test', function () {
                yield from [];
            }, new Meta)->withinConversation('approval-conversation', $this->conversationParticipant())
            : parent::stream($prompt, $attachments, $provider, $model, $timeout);
    }
}

it('leaves a rejection unacknowledged when the agent asks for another tool', function (): void {
    Converse::agent('support', InsistingApprovalAgent::class)->connection('telegram');

    Converse::incoming('support', Message::make(
        new Thread('telegram', 'C1', 'T1'),
        'hello',
        new User('U1'),
        new DateTimeImmutable,
    )->withDirectMessage());

    Converse::incoming('support', new Action(
        thread: new Thread('telegram', 'C1', 'T1'),
        actionId: Approval::REJECT_ACTION,
        user: new User('U1'),
        value: $this->converse->sent()[0]['content']->children()[1]->children()[0]->value(),
    ));

    expect($this->converse->sent())->toHaveCount(2)
        ->and($this->converse->sent()[1]['content']->title())->toBe('Approval required');
});

class InsistingApprovalAgent extends ApprovalAgent
{
    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        return parent::stream('hello', $attachments, $provider, $model, $timeout);
    }
}

it('leaves a rejection unacknowledged when the agent explains it', function (): void {
    Converse::agent('support', ApprovalAgent::class)->connection('telegram');

    Converse::incoming('support', Message::make(
        new Thread('telegram', 'C1', 'T1'),
        'hello',
        new User('U1'),
        new DateTimeImmutable,
    )->withDirectMessage());

    Converse::incoming('support', new Action(
        thread: new Thread('telegram', 'C1', 'T1'),
        actionId: Approval::REJECT_ACTION,
        user: new User('U1'),
        value: $this->converse->sent()[0]['content']->children()[1]->children()[0]->value(),
    ));

    $this->converse->assertSent('Deployment deleted.');

    expect($this->converse->sent())->toHaveCount(2)
        ->and($this->converse->statuses()->last()['status'])->toBe(ThreadStatus::Idle);
});

it('refuses an approval resumed by another user', function (): void {
    Converse::agent('support', ApprovalAgent::class)->connection('telegram');

    Converse::incoming('support', Message::make(
        new Thread('telegram', 'C1', 'T1'),
        'hello',
        new User('U1'),
        new DateTimeImmutable,
    )->withDirectMessage());

    $card = $this->converse->sent()[0]['content'];

    Converse::incoming('support', new Action(
        thread: new Thread('telegram', 'C1', 'T1'),
        actionId: Approval::APPROVE_ACTION,
        user: new User('U2'),
        value: $card->children()[1]->children()[0]->value(),
    ));

    $this->converse->assertSent('Only the person who asked can answer this approval request.');

    expect($this->converse->sent())->toHaveCount(2);
});

it('lets anyone answer an approval that a schedule started', function (): void {
    Converse::agent('support', ApprovalAgent::class)->connection('slack');

    Converse::get('support')->thread('slack', 'C1')->prompt('Clean up the old deployments.');

    $card = $this->converse->sent()[0]['content'];

    Converse::incoming('support', new Action(
        thread: new Thread('slack', 'C1'),
        actionId: Approval::APPROVE_ACTION,
        user: new User('U9'),
        value: $card->children()[1]->children()[0]->value(),
    ));

    $this->converse->assertSent('Deployment deleted.');
});

it('keeps the approval usable when the resumed run fails', function (): void {
    $thread = new Thread('telegram', 'C1', 'T1');
    $failing = true;

    Converse::agent('support', function () use (&$failing): ApprovalAgent {
        return $failing ? new UnavailableApprovalAgent : new ApprovalAgent;
    })->connection('telegram');

    Converse::incoming('support', Message::make($thread, 'hello', new User('U1'), new DateTimeImmutable)->withDirectMessage());

    $approval = new Action(
        thread: $thread,
        actionId: Approval::APPROVE_ACTION,
        user: new User('U1'),
        value: $this->converse->sent()[0]['content']->children()[1]->children()[0]->value(),
        eventId: 'A1',
    );

    expect(fn () => Converse::incoming('support', $approval))
        ->toThrow(RuntimeException::class, 'provider unavailable')
        ->and($this->converse->statuses()->last()['status'])->toBe(ThreadStatus::Idle);

    $failing = false;

    Converse::incoming('support', $approval);

    $this->converse->assertSent('Deployment deleted.');

    expect($this->converse->sent())->toHaveCount(2);
});

class UnavailableApprovalAgent extends ApprovalAgent
{
    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        return $prompt instanceof Decisions
            ? throw new RuntimeException('provider unavailable')
            : parent::stream($prompt, $attachments, $provider, $model, $timeout);
    }
}

it('refuses to resume an approval for an agent that cannot remember the conversation', function (): void {
    $thread = new Thread('telegram', 'C1', 'T1');
    $remembering = true;

    Converse::agent('support', function () use (&$remembering): Agent {
        return $remembering ? new ApprovalAgent : new SupportAgent;
    })->connection('telegram');

    Converse::incoming('support', Message::make($thread, 'hello', new User('U1'), new DateTimeImmutable)->withDirectMessage());

    $remembering = false;

    Converse::incoming('support', new Action(
        thread: $thread,
        actionId: Approval::APPROVE_ACTION,
        user: new User('U1'),
        value: $this->converse->sent()[0]['content']->children()[1]->children()[0]->value(),
    ));

    $this->converse->assertSent('This agent cannot resume approval requests.');

    expect($this->converse->sent())->toHaveCount(2);
});

it('says so when a pending approval has no conversation to resume', function (): void {
    Converse::agent('support', MemorylessApprovalAgent::class)->connection('telegram');

    Converse::incoming('support', Message::make(
        new Thread('telegram', 'C1', 'T1'),
        'hello',
        new User('U1'),
        new DateTimeImmutable,
    )->withDirectMessage());

    $this->converse->assertSent('Tool approval requires durable Laravel AI memory.');

    expect($this->converse->sent())->toHaveCount(1);
});

class MemorylessApprovalAgent extends ApprovalAgent
{
    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        return new StreamableAgentResponse('test', function () {
            yield new ToolApprovalRequest(
                'approval',
                new Collection([new PendingApproval('tool-1', 'deleteDeployment', [])]),
                time(),
            );
        }, new Meta);
    }
}

it('delivers a registered callback ahead of agent approval handling', function (): void {
    Bus::fake([DeliverActionCallback::class]);
    Converse::agent('support', ApprovalAgent::class)->connection('telegram');

    $thread = new Thread('telegram', 'C1', 'T1');
    $card = app(ThreadContext::class)->for($thread->withBot('support'), fn (): Card => app(CallbackRegistry::class)->prepare(
        Card::make('Deploy')->withChildren(Actions::make(
            Button::make(Approval::APPROVE_ACTION)->withValue('1042')->withCallbackUrl('https://hooks.example.com/deploy'),
        )),
    ));

    Converse::incoming('support', new Action(
        thread: $thread,
        actionId: Approval::APPROVE_ACTION,
        user: new User('U1'),
        value: $card->children()[0]->children()[0]->value(),
    ));

    Bus::assertDispatched(DeliverActionCallback::class);

    $this->converse->assertNothingSent();
});
