<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Laravel\Converse\Approval;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Events\ApprovalRequested;
use Laravel\Converse\Events\ApprovalResolved;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\ApprovalAgent;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    BareAgentDriver::$sent = [];

    bindConnection(new BareAgentDriver(['name' => 'bare']), 'bare');

    $this->thread = new Thread('bare', 'C1', 'T1');
});

it('confirms a tool decision with a new message when the platform cannot edit', function (): void {
    Event::fake([ApprovalRequested::class, ApprovalResolved::class]);

    Converse::agent('support', ApprovalAgent::class)->connection('bare');

    Converse::incoming('support', Message::make($this->thread, 'clean up the deployments', new User('U1'), new DateTimeImmutable)->withDirectMessage());

    $card = BareAgentDriver::$sent[0];

    Event::assertDispatched(ApprovalRequested::class, fn (ApprovalRequested $event): bool => $event->thread()->connection() === 'bare' && $event->request()->id() === 'M1');

    expect($card)->toBeInstanceOf(Card::class)
        ->and(Converse::get('support')->thread('bare', 'C1', 'T1')->supports(Capability::EditMessage))->toBeFalse();

    Converse::incoming('support', new Action(
        thread: $this->thread,
        actionId: Approval::APPROVE_ACTION,
        user: new User('U1'),
        value: $card->children()[1]->children()[0]->value(),
    ));

    expect(BareAgentDriver::$sent)->toHaveCount(3)
        ->and((string) BareAgentDriver::$sent[1])->toContain('Deployment deleted.')
        ->and(BareAgentDriver::$sent[2])->toBeInstanceOf(Card::class)
        ->and(BareAgentDriver::$sent[2]->title())->toBe('Approved tool request');

    Event::assertDispatched(ApprovalResolved::class, fn (ApprovalResolved $event): bool => $event->thread()->connection() === 'bare' && $event->request()->id() === 'M1' && $event->isApproved());
});

class BareAgentDriver extends Driver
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
