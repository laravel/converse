<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Concerns;

use Illuminate\Support\Str;
use Laravel\Converse\Approval;
use Laravel\Converse\ApprovalTool;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Contracts\Drivers\SupportsEditMessages;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;

trait RendersApprovalCards
{
    public function requestApproval(Thread $thread, Approval $approval): SentMessage
    {
        return $this->sendMessage($thread, $this->approvalCard($approval));
    }

    /**
     * @param  array<string, bool>  $decisions
     */
    public function resolveApproval(Thread $thread, SentMessage $request, array $decisions): SentMessage
    {
        $card = Card::make(Approval::decisionSummary($decisions));

        $driver = $this;

        if ($driver instanceof SupportsEditMessages) {
            return $driver->editMessage($thread, $request->id(), $card);
        }

        return $this->sendMessage($thread, $card);
    }

    protected function approvalCard(Approval $approval): Card
    {
        $children = $approval->tools()->map(fn (ApprovalTool $tool): Fields => $this->approvalToolFields($tool))->all();

        $children[] = Actions::make(
            Button::make(Approval::APPROVE_ACTION)->withLabel('Approve')->withValue($approval->token())->primary(),
            Button::make(Approval::REJECT_ACTION)->withLabel('Reject')->withValue($approval->token())->danger(),
        );

        return Card::make($approval->summary())->withChildren(...$children);
    }

    protected function approvalToolFields(ApprovalTool $tool): Fields
    {
        $fields = [Field::make('Tool', $tool->name())];

        if ($tool->reason() !== null && $tool->reason() !== '') {
            $fields[] = Field::make('Reason', $tool->reason());
        }

        foreach ($tool->arguments() as $name => $value) {
            $fields[] = Field::make((string) $name, $this->approvalArgument($value));
        }

        return Fields::make(...array_slice($fields, 0, Fields::MAX_FIELDS));
    }

    protected function approvalArgument(mixed $value): string
    {
        $value = match (true) {
            is_string($value) => $value,
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        };

        return $value === '' ? '—' : Str::limit($value, 300);
    }
}
