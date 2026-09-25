<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\Concerns\InteractsWithAgentContext;
use Laravel\Converse\Contracts\RequiresCapability;
use Laravel\Converse\Enums\Capability;

#[Strict]
class UpdateStatus implements RequiresCapability, Tool
{
    use InteractsWithAgentContext;

    public function description(): string
    {
        return 'Show a typing indicator in the active thread. Converse already keeps the indicator alive for the whole run, so use this only to describe the current step.';
    }

    public function capability(): Capability
    {
        return Capability::UpdateStatus;
    }

    public function handle(Request $request): string
    {
        $request->validate(['status' => ['nullable', 'string', 'max:100']]);

        $thread = $this->thread();

        if (! $thread->supports($this->capability())) {
            return 'The active platform does not support typing indicators.';
        }

        $status = $request->string('status')->value();

        $thread->typing(blank($status) ? null : $status);

        return 'Typing indicator updated.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->description('A short status describing the current step, a few words at most. Pass null for a plain typing indicator.')->nullable()->required(),
        ];
    }
}
