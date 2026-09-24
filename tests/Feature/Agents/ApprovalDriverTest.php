<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Laravel\Converse\Ai\AgentRunner;
use Laravel\Converse\Approval;
use Laravel\Converse\ApprovalTool;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Events\ApprovalRequested;
use Laravel\Converse\Events\ApprovalResolved;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\ApprovalAgent;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    ApprovalDriver::$sent = [];
    ApprovalDriver::$approvals = [];
    ApprovalDriver::$resolutions = [];

    bindConnection(new ApprovalDriver(['name' => 'web']), 'web');

    Converse::agent('support', ApprovalAgent::class)->connection('web');

    $this->thread = new Thread('web', 'U1:C1', directMessage: true);
});

it('lets the driver present the approval its own way', function (): void {
    Converse::incoming('support', new Message($this->thread, 'clean up', new User('U1'), new DateTimeImmutable, isDirectMessage: true));

    expect(ApprovalDriver::$sent)->toBeEmpty()
        ->and(ApprovalDriver::$approvals)->toHaveCount(1);

    $approval = ApprovalDriver::$approvals[0];

    expect($approval->token())->toHaveLength(40)
        ->and($approval->tools()->map->toArray()->all())->toBe([
            ['id' => 'tool-1', 'name' => 'deleteDeployment', 'arguments' => [], 'reason' => null],
        ])
        ->and(MessageModel::query()->where('role', 'bot')->sole()->getAttribute('text'))->toBe('Approval required');
});

it('resolves the approval through the driver when the user approves', function (): void {
    Converse::incoming('support', new Message($this->thread, 'clean up', new User('U1'), new DateTimeImmutable, isDirectMessage: true));

    $token = ApprovalDriver::$approvals[0]->token();

    Converse::incoming('support', new Action(thread: $this->thread, actionId: AgentRunner::APPROVE_ACTION, user: new User('U1'), value: $token, isDirectMessage: true));

    expect(ApprovalDriver::$resolutions)->toBe([['request' => 'approval-'.$token, 'decisions' => ['tool-1' => true]]])
        ->and(ApprovalDriver::$sent)->toHaveCount(1)
        ->and((string) ApprovalDriver::$sent[0])->toContain('Deployment deleted.')
        ->and(MessageModel::query()->where('external_id', 'approval-'.$token)->sole()->getAttribute('text'))->toBe('Approved tool request');
});

it('resolves the approval through the driver when the user rejects', function (): void {
    Converse::incoming('support', new Message($this->thread, 'clean up', new User('U1'), new DateTimeImmutable, isDirectMessage: true));

    $token = ApprovalDriver::$approvals[0]->token();

    Converse::incoming('support', new Action(thread: $this->thread, actionId: AgentRunner::REJECT_ACTION, user: new User('U1'), value: $token, isDirectMessage: true));

    expect(ApprovalDriver::$resolutions)->toBe([['request' => 'approval-'.$token, 'decisions' => ['tool-1' => false]]])
        ->and(MessageModel::query()->where('external_id', 'approval-'.$token)->sole()->getAttribute('text'))->toBe('Rejected tool request');
});

it('exposes approvals to handlers through the thread', function (): void {
    $thread = Converse::registered('support')->thread('web', 'U1:C1');

    $approval = new Approval('token', [new ApprovalTool('call-1', 'refund', ['order' => 42], 'Large refund')]);

    $request = $thread->requestApproval($approval);
    $thread->resolveApproval($request, $approval->decisions(true));

    expect($request->id())->toBe('approval-token')
        ->and(ApprovalDriver::$approvals[0]->toArray())->toBe([
            'token' => 'token',
            'tools' => [['id' => 'call-1', 'name' => 'refund', 'arguments' => ['order' => 42], 'reason' => 'Large refund']],
        ])
        ->and(ApprovalDriver::$resolutions)->toBe([['request' => 'approval-token', 'decisions' => ['call-1' => true]]]);
});

it('presents nothing itself when the driver does not override the defaults', function (): void {
    Event::fake([ApprovalRequested::class, ApprovalResolved::class]);

    BareApprovalDriver::$sent = [];

    bindConnection(new BareApprovalDriver(['name' => 'bare']), 'bare');
    Converse::agent('support', ApprovalAgent::class)->connection('bare');

    $thread = new Thread('bare', 'C1', directMessage: true);

    Converse::incoming('support', new Message($thread, 'clean up', new User('U1'), new DateTimeImmutable, isDirectMessage: true));

    Event::assertDispatched(ApprovalRequested::class, function (ApprovalRequested $event) use (&$token): bool {
        $token = $event->approval()->token();

        return $event->thread()->connection() === 'bare'
            && $event->approval()->tools()->map->name()->all() === ['deleteDeployment'];
    });

    expect(BareApprovalDriver::$sent)->toBeEmpty()
        ->and(MessageModel::query()->where('external_id', 'approval-'.$token)->sole()->getAttribute('text'))->toBe('Approval required');

    Converse::incoming('support', new Action(thread: $thread, actionId: AgentRunner::APPROVE_ACTION, user: new User('U1'), value: $token, isDirectMessage: true));

    Event::assertDispatched(ApprovalResolved::class, fn (ApprovalResolved $event): bool => $event->thread()->connection() === 'bare' && $event->request()->id() === 'approval-'.$token && $event->isApproved());

    expect((string) BareApprovalDriver::$sent[0])->toContain('Deployment deleted.')
        ->and(MessageModel::query()->where('external_id', 'approval-'.$token)->sole()->getAttribute('text'))->toBe('Approved tool request');
});

it('dispatches approval events for a driver that renders its own approval', function (): void {
    Event::fake([ApprovalRequested::class, ApprovalResolved::class]);

    Converse::incoming('support', new Message($this->thread, 'clean up', new User('U1'), new DateTimeImmutable, isDirectMessage: true));

    $token = ApprovalDriver::$approvals[0]->token();

    Event::assertDispatched(ApprovalRequested::class, fn (ApprovalRequested $event): bool => $event->approval()->token() === $token
        && $event->request()->id() === 'approval-'.$token);

    Converse::incoming('support', new Action(thread: $this->thread, actionId: AgentRunner::REJECT_ACTION, user: new User('U1'), value: $token, isDirectMessage: true));

    Event::assertDispatched(ApprovalResolved::class, fn (ApprovalResolved $event): bool => $event->decisions() === ['tool-1' => false]
        && ! $event->isApproved());
});

it('resolves a pending approval from a plain text reply', function (): void {
    Converse::incoming('support', new Message($this->thread, 'clean up', new User('U1'), new DateTimeImmutable, isDirectMessage: true));

    $token = ApprovalDriver::$approvals[0]->token();

    Converse::incoming('support', new Message($this->thread, 'yes', new User('U1'), new DateTimeImmutable, isDirectMessage: true));

    expect(ApprovalDriver::$resolutions)->toBe([['request' => 'approval-'.$token, 'decisions' => ['tool-1' => true]]])
        ->and((string) ApprovalDriver::$sent[0])->toContain('Deployment deleted.');
});

it('rejects a pending approval from a plain text reply', function (): void {
    Converse::incoming('support', new Message($this->thread, 'clean up', new User('U1'), new DateTimeImmutable, isDirectMessage: true));

    $token = ApprovalDriver::$approvals[0]->token();

    Converse::incoming('support', new Message($this->thread, 'cancel', new User('U1'), new DateTimeImmutable, isDirectMessage: true));

    expect(ApprovalDriver::$resolutions)->toBe([['request' => 'approval-'.$token, 'decisions' => ['tool-1' => false]]]);
});

it('leaves a message that is not a decision to the agent', function (): void {
    Converse::incoming('support', new Message($this->thread, 'clean up', new User('U1'), new DateTimeImmutable, isDirectMessage: true));

    Converse::incoming('support', new Message($this->thread, 'what would that delete?', new User('U1'), new DateTimeImmutable, isDirectMessage: true));

    expect(ApprovalDriver::$resolutions)->toBeEmpty()
        ->and(ApprovalDriver::$approvals)->toHaveCount(2);
});

it('treats a decision reply as an ordinary message when nothing is pending', function (): void {
    Converse::incoming('support', new Message($this->thread, 'yes', new User('U1'), new DateTimeImmutable, isDirectMessage: true));

    expect(ApprovalDriver::$resolutions)->toBeEmpty()
        ->and(ApprovalDriver::$approvals)->toHaveCount(1);
});

it('ignores a decision reply from another user', function (): void {
    Converse::incoming('support', new Message($this->thread, 'clean up', new User('U1'), new DateTimeImmutable, isDirectMessage: true));

    Converse::incoming('support', new Message($this->thread, 'yes', new User('U2'), new DateTimeImmutable, isDirectMessage: true));

    expect(ApprovalDriver::$resolutions)->toBeEmpty();
});

class ApprovalDriver extends Driver
{
    /** @var array<int, Card|Markdown|string> */
    public static array $sent = [];

    /** @var array<int, Approval> */
    public static array $approvals = [];

    /** @var array<int, array{request: string, decisions: array<string, bool>}> */
    public static array $resolutions = [];

    public function verify(Request $request): bool
    {
        return true;
    }

    /** @return iterable<int, never> */
    public function events(array $payload): iterable
    {
        return [];
    }

    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        static::$sent[] = $content;

        return new SentMessage($thread, 'M'.count(static::$sent));
    }

    public function requestApproval(Thread $thread, Approval $approval): SentMessage
    {
        static::$approvals[] = $approval;

        return new SentMessage($thread, 'approval-'.$approval->token());
    }

    /** @param  array<string, bool>  $decisions */
    public function resolveApproval(Thread $thread, SentMessage $request, array $decisions): SentMessage
    {
        static::$resolutions[] = ['request' => $request->id(), 'decisions' => $decisions];

        return $request;
    }
}

class BareApprovalDriver extends Driver
{
    /** @var array<int, Card|Markdown|string> */
    public static array $sent = [];

    public function verify(Request $request): bool
    {
        return true;
    }

    /** @return iterable<int, never> */
    public function events(array $payload): iterable
    {
        return [];
    }

    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        static::$sent[] = $content;

        return new SentMessage($thread, 'M'.count(static::$sent));
    }
}
