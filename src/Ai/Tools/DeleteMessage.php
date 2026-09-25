<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\Concerns\InteractsWithAgentContext;
use Laravel\Converse\Contracts\RequiresCapability;
use Laravel\Converse\Enums\Capability;

#[Strict]
class DeleteMessage implements Approvable, RequiresCapability, Tool
{
    use InteractsWithAgentContext;
    use InteractsWithApprovals;

    public function description(): string
    {
        return 'Delete a message this bot posted in the active thread. Deletion cannot be undone, and messages from other users cannot be deleted.';
    }

    public function capability(): Capability
    {
        return Capability::DeleteMessage;
    }

    public function handle(Request $request): string
    {
        $request->validate(['message_id' => ['required', 'string', 'max:255']]);

        $thread = $this->thread();

        if (! $thread->supports($this->capability())) {
            return 'The active platform does not support deleting messages.';
        }

        $messageId = $request->string('message_id')->value();

        if (! $thread->hasSent($messageId)) {
            return 'That message was not posted by this bot, so it cannot be deleted.';
        }

        $thread->delete($messageId);

        return 'Message deleted.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'message_id' => $schema->string()->description('The ID of a message this bot posted in the active thread, taken from a [CreateMessage] or [ListMessages] result. Never invent an ID.')->required(),
        ];
    }
}
