<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Events\StreamEvent;

class StreamingAgent extends MemoryAgent
{
    /** @var array<int, StreamEvent> */
    public static array $events = [];

    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        $events = static::$events;

        return new StreamableAgentResponse('test', function () use ($events) {
            yield from $events;
        }, new Meta)->withinConversation($this->currentConversation() ?? 'streaming-conversation', $this->conversationParticipant());
    }
}
