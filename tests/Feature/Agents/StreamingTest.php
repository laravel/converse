<?php

declare(strict_types=1);

use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\ToolCall as InvokedTool;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolCall;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\MemoryAgent;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    $this->converse = Converse::fake();
});

it('tells the thread which tool the agent is running', function (): void {
    Converse::agent('support', ToolCallingAgent::class)->connection('telegram');

    Converse::incoming('support', new Message(
        new Thread('telegram', 'C1', 'T1'),
        'delete the old deployment',
        new User('U1'),
        new DateTimeImmutable,
        isDirectMessage: true,
    ));

    expect(collect($this->converse->statuses())->pluck('status')->all())
        ->toBe([null, 'Running deleteDeployment...', ThreadStatus::Idle]);

    $this->converse->assertSent('Deployment deleted.');
});

class ToolCallingAgent extends MemoryAgent
{
    public function stream(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Lab|array|string|null $provider = null, ?string $model = null, ?int $timeout = null): StreamableAgentResponse
    {
        return new StreamableAgentResponse('test', function () {
            yield new ToolCall('call-1', new InvokedTool('tool-1', 'deleteDeployment', []), time());

            yield new TextDelta('delta', 'message', 'Deployment deleted.', time());
        }, new Meta)->withinConversation($this->currentConversation() ?? 'conversation-one', $this->conversationParticipant());
    }
}
