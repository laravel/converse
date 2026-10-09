<?php

declare(strict_types=1);

use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Converse\Ai\RecordedPromptConversationStore;

beforeEach(function (): void {
    $this->inner = Mockery::mock(ConversationStore::class);
    $this->store = new RecordedPromptConversationStore($this->inner, 'conversation-1', 'message-1', 'Hi there');
});

it('hands back the recorded prompt instead of storing it again', function (): void {
    $this->inner->shouldNotReceive('storeUserMessage');

    expect($this->store->storeUserMessage('conversation-1', 'user', 7, 'Agent', new UserMessage('Hi there')))->toBe('message-1');
});

it('stores any other message', function (string $conversationId, string $content): void {
    $this->inner->shouldReceive('storeUserMessage')->once()->andReturn('message-2');

    expect($this->store->storeUserMessage($conversationId, 'user', 7, 'Agent', new UserMessage($content)))->toBe('message-2');
})->with([
    'other conversation' => ['conversation-2', 'Hi there'],
    'other content' => ['conversation-1', 'Something else'],
]);

it('passes everything else through', function (): void {
    $prompt = Mockery::mock(AgentPrompt::class);
    $response = Mockery::mock(AgentResponse::class);

    $this->inner->shouldReceive('latestConversationId')->with('user', 7, 'Agent')->andReturn('conversation-1');
    $this->inner->shouldReceive('storeConversation')->with('user', 7, 'Title', null)->andReturn('conversation-3');
    $this->inner->shouldReceive('storeAssistantMessage')->with('conversation-1', 'user', 7, $prompt, $response, null)->andReturn('message-3');
    $this->inner->shouldReceive('storeApprovalResults')->once()->with('conversation-1', []);

    expect($this->store->latestConversationId('user', 7, 'Agent'))->toBe('conversation-1')
        ->and($this->store->storeConversation('user', 7, 'Title'))->toBe('conversation-3')
        ->and($this->store->storeAssistantMessage('conversation-1', 'user', 7, $prompt, $response))->toBe('message-3');

    $this->store->storeApprovalResults('conversation-1', []);
});

it('leaves the recorded prompt out of the history the turn is sent with', function (): void {
    $this->inner->shouldReceive('getLatestConversationMessages')->with('conversation-1', 11)->andReturn(collect([
        new UserMessage('Earlier'),
        new AssistantMessage('Answer'),
        new Message('user', 'Hi there'),
    ]));

    expect($this->store->getLatestConversationMessages('conversation-1', 10)->map->content->all())->toBe(['Earlier', 'Answer']);
});

it('keeps the history of another conversation or without the prompt at the end', function (string $conversationId, string $last): void {
    $this->inner->shouldReceive('getLatestConversationMessages')->andReturn(collect([new UserMessage('Earlier'), new UserMessage($last)]));

    expect($this->store->getLatestConversationMessages($conversationId, 10))->toHaveCount(2);
})->with([
    'other conversation' => ['conversation-2', 'Hi there'],
    'different last message' => ['conversation-1', 'Something else'],
]);

it('keeps every message the fetched records expand into once the recorded prompt is left out', function (): void {
    $this->inner->shouldReceive('getLatestConversationMessages')->with('conversation-1', 3)->andReturn(collect([
        new UserMessage('First'),
        new AssistantMessage('Second'),
        new UserMessage('Third'),
        new Message('user', 'Hi there'),
    ]));

    expect($this->store->getLatestConversationMessages('conversation-1', 2)->map->content->all())->toBe(['First', 'Second', 'Third']);
});

it('keeps every fetched message when the prompt is not at the end', function (): void {
    $this->inner->shouldReceive('getLatestConversationMessages')->with('conversation-1', 2)->andReturn(collect([
        new AssistantMessage('Second'),
        new UserMessage('Third'),
    ]));

    expect($this->store->getLatestConversationMessages('conversation-1', 1)->map->content->all())->toBe(['Second', 'Third']);
});

it('keeps a tool call with its result when the records expand past the history limit', function (): void {
    $call = new ToolCall('call-1', 'lookup', []);

    $this->inner->shouldReceive('getLatestConversationMessages')->with('conversation-1', 3)->andReturn(collect([
        new UserMessage('Look it up'),
        new AssistantMessage('', collect([$call])),
        new ToolResultMessage(collect([new ToolResult('call-1', 'lookup', [], 'Found it')])),
        new AssistantMessage('Here it is'),
        new Message('user', 'Hi there'),
    ]));

    $history = $this->store->getLatestConversationMessages('conversation-1', 2);

    expect($history)->toHaveCount(4)
        ->and($history->first())->toBeInstanceOf(UserMessage::class)
        ->and($history->get(1)->toolCalls->all())->toBe([$call])
        ->and($history->get(2))->toBeInstanceOf(ToolResultMessage::class)
        ->and($history->last()->content)->toBe('Here it is');
});
