<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Laravel\Converse\Approval;
use Laravel\Converse\ApprovalTool;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Drivers\Concerns\RendersApprovalCards;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;

it('renders every tool with its arguments and reason', function (): void {
    $card = new CardRenderingDriver([])->render(new Approval('secret', [
        new ApprovalTool('call-1', 'deleteDeployment', ['deployment' => 'prod-42', 'force' => true]),
        new ApprovalTool('call-2', 'restartServer', [], 'Production server'),
    ]));

    [$first, $second, $actions] = $card->children();

    expect($card->title())->toBe('Approval required')
        ->and($first)->toBeInstanceOf(Fields::class)
        ->and($first->fallbackText())->toBe("Tool: deleteDeployment\ndeployment: prod-42\nforce: true")
        ->and($second)->toBeInstanceOf(Fields::class)
        ->and($second->fallbackText())->toBe("Tool: restartServer\nReason: Production server")
        ->and($actions)->toBeInstanceOf(Actions::class)
        ->and($actions->children())->each->toBeInstanceOf(Button::class)
        ->and($actions->children()[0]->id())->toBe(Approval::APPROVE_ACTION)
        ->and($actions->children()[0]->value())->toBe('secret')
        ->and($actions->children()[1]->id())->toBe(Approval::REJECT_ACTION)
        ->and($actions->children()[1]->value())->toBe('secret');
});

it('renders non scalar and empty arguments without failing', function (): void {
    $card = new CardRenderingDriver([])->render(new Approval('secret', [
        new ApprovalTool('call-1', 'refund', [
            'items' => ['a', 'b'],
            'note' => '',
            'user' => null,
            'amount' => 12.5,
        ]),
    ]));

    expect($card->children()[0]->fallbackText())->toBe("Tool: refund\nitems: [\"a\",\"b\"]\nnote: —\nuser: null\namount: 12.5");
});

it('caps a tool at twenty five fields', function (): void {
    $card = new CardRenderingDriver([])->render(new Approval('secret', [
        new ApprovalTool('call-1', 'bulk', array_map(strval(...), range(1, 40))),
    ]));

    expect($card->children()[0]->children())->toHaveCount(25);
});

it('titles the decision card from the decision map', function (): void {
    $driver = new CardRenderingDriver([]);
    $thread = new Thread('cards', 'C1');

    $driver->resolveApproval($thread, new SentMessage($thread, 'M1'), ['call-1' => true]);
    $driver->resolveApproval($thread, new SentMessage($thread, 'M2'), ['call-1' => false]);

    expect($driver->sent[0]->title())->toBe('Approved tool request')
        ->and($driver->sent[1]->title())->toBe('Rejected tool request');
});

class CardRenderingDriver extends Driver
{
    use RendersApprovalCards;

    /** @var array<int, Card> */
    public array $sent = [];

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
        $this->sent[] = $content;

        return new SentMessage($thread, 'M'.count($this->sent));
    }

    public function render(Approval $approval): Card
    {
        return $this->approvalCard($approval);
    }
}
