<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Laravel\Ai\Responses\Data;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\UrlCitation;
use Laravel\Ai\Streaming\Events\Citation;
use Laravel\Ai\Streaming\Events\ProviderToolEvent;
use Laravel\Ai\Streaming\Events\ReasoningDelta;
use Laravel\Ai\Streaming\Events\ReasoningEnd;
use Laravel\Ai\Streaming\Events\ReasoningStart;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\StreamStart;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolCall;
use Laravel\Ai\Streaming\Events\ToolResult;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Drivers\Web\WebDriver;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\ApprovalAgent;
use Laravel\Converse\Tests\Fixtures\MessageHandler;
use Laravel\Converse\Tests\Fixtures\StreamingAgent;
use Laravel\Converse\Tests\Fixtures\SupportAgent;
use Laravel\Converse\Thread;

function webDriver(): WebDriver
{
    $driver = Converse::connection('web');

    expect($driver)->toBeInstanceOf(WebDriver::class);

    return $driver;
}

function webUser(string $id = 'u1'): Authenticatable
{
    $user = new Authenticatable;
    $user->incrementing = false;
    $user->forceFill(['id' => $id]);

    return $user;
}

/**
 * @return Collection<int, array<string, mixed>>
 */
function webFrames(string $body): Collection
{
    return collect(explode("\n\n", trim($body)))
        ->filter(fn (string $frame): bool => str_starts_with($frame, 'data: '))
        ->map(fn (string $frame): array => (array) json_decode(substr($frame, 6), true, flags: JSON_THROW_ON_ERROR))
        ->values();
}

/**
 * @param  array<string, mixed>  $payload
 * @return Collection<int, array<string, mixed>>
 */
function webSend(array $payload = [], string $bot = 'support'): Collection
{
    return webFrames(test()->actingAs(webUser())
        ->postJson("/converse/{$bot}/web", $payload === [] ? webPrompt('hello') : $payload)
        ->streamedContent());
}

/**
 * @return array<string, mixed>
 */
function webPrompt(string $text, string $threadId = 'c1', string $messageId = 'm1'): array
{
    return [
        'threadId' => $threadId,
        'runId' => 'r1',
        'messages' => [['id' => $messageId, 'role' => 'user', 'content' => $text]],
    ];
}

beforeEach(function (): void {
    MessageHandler::$callback = null;
    StreamingAgent::$events = [];
    SupportAgent::fake(['Hello!']);
});

it('ships a web connection that never verifies a webhook', function (): void {
    expect(webDriver()->platform())->toBe('web')
        ->and(webDriver()->connection())->toBe('web')
        ->and(webDriver()->verify(Request::create('/converse/support/web', 'POST')))->toBeFalse();
});

it('advertises streaming and typing indicators', function (): void {
    Converse::bot('support', MessageHandler::class)->connection('web');

    $thread = new Thread('web', 'u1:c1', null, null, true, 'support');

    expect($thread->supports(Capability::StreamMessage))->toBeTrue()
        ->and($thread->supports(Capability::UpdateStatus))->toBeTrue();
});

it('scopes a conversation to the person sending it', function (): void {
    [$event] = iterator_to_array(webDriver()->events(['user' => 'u1', 'conversation' => 'c1', 'text' => 'Hello there']));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->text())->toBe('Hello there')
        ->and($event->isDirectMessage())->toBeTrue()
        ->and($event->thread()->channel()->id())->toBe('u1:c1');
});

it('turns a slash prefixed message into a command', function (): void {
    [$event] = iterator_to_array(webDriver()->events(['user' => 'u1', 'conversation' => 'c1', 'text' => '/help me now']));

    expect($event)->toBeInstanceOf(Command::class)
        ->and($event->command())->toBe('help')
        ->and($event->text())->toBe('me now');
});

it('turns a resumed approval into an action', function (): void {
    [$event] = iterator_to_array(webDriver()->events([
        'user' => 'u1',
        'conversation' => 'c1',
        'action' => ['id' => 'converse-approve-tools', 'value' => 'token'],
    ]));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId())->toBe('converse-approve-tools')
        ->and($event->value())->toBe('token');
});

it('brackets a handler reply with the run and the message', function (): void {
    MessageHandler::$callback = fn (Message $message): mixed => $message->thread()->send('Hi there');

    Converse::bot('support', MessageHandler::class)->connection('web');

    $frames = webSend();

    expect($frames->pluck('type')->all())
        ->toBe(['RUN_STARTED', 'TEXT_MESSAGE_START', 'TEXT_MESSAGE_CONTENT', 'TEXT_MESSAGE_END', 'RUN_FINISHED'])
        ->and($frames[0])->toBe(['type' => 'RUN_STARTED', 'threadId' => 'c1', 'runId' => 'r1'])
        ->and($frames[1]['role'])->toBe('assistant')
        ->and($frames[2]['delta'])->toBe('Hi there')
        ->and($frames[4]['userMessageId'])->toBe('m1')
        ->and($frames[4]['messageId'])->toBe($frames[1]['messageId']);
});

it('streams generated deltas into the message that finishes the run', function (): void {
    Converse::agent('support', SupportAgent::class)->connection('web');

    $frames = webSend();
    $deltas = $frames->where('type', 'TEXT_MESSAGE_CONTENT');

    expect($deltas)->not->toBeEmpty()
        ->and($deltas->pluck('delta')->implode(''))->toBe('Hello!')
        ->and($deltas->pluck('messageId')->unique()->all())->toBe([$frames->last()['messageId']])
        ->and($frames->where('type', 'TEXT_MESSAGE_START'))->toHaveCount(1)
        ->and($frames->where('type', 'TEXT_MESSAGE_END'))->toHaveCount(1);
});

it('reports a tool call and its result as the agent runs it', function (): void {
    StreamingAgent::$events = [
        new ToolCall('call', new Data\ToolCall('tool-1', 'searchDocs', ['query' => 'passwords']), time()),
        new ToolResult(
            'result',
            new Data\ToolResult('tool-1', 'searchDocs', [], 'Two pages.', 'result-1'),
            successful: true,
            error: null,
            timestamp: time(),
        ),
        new TextDelta('delta', 'message', 'Here you go.', time()),
    ];

    Converse::agent('support', StreamingAgent::class)->connection('web');

    $frames = webSend();

    expect($frames->pluck('type')->reject(fn (string $type): bool => $type === 'CUSTOM')->values()->all())->toBe([
        'RUN_STARTED',
        'TOOL_CALL_START',
        'TOOL_CALL_ARGS',
        'TOOL_CALL_END',
        'TOOL_CALL_RESULT',
        'TEXT_MESSAGE_START',
        'TEXT_MESSAGE_CONTENT',
        'TEXT_MESSAGE_END',
        'RUN_FINISHED',
    ])
        ->and($frames->firstWhere('type', 'TOOL_CALL_START'))
        ->toBe(['type' => 'TOOL_CALL_START', 'toolCallId' => 'tool-1', 'toolCallName' => 'searchDocs'])
        ->and($frames->firstWhere('type', 'TOOL_CALL_ARGS')['delta'])->toBe('{"query":"passwords"}')
        ->and($frames->where('type', 'TEXT_MESSAGE_CONTENT')->pluck('delta')->implode(''))->toBe('Here you go.');

    $result = $frames->firstWhere('type', 'TOOL_CALL_RESULT');

    expect($result['content'])->toBe('Two pages.')
        ->and($result['messageId'])->toBe('result-1')
        ->and($result)->not->toHaveKey('metadata');
});

it('streams every kind of event the agent produces', function (): void {
    StreamingAgent::$events = [
        new StreamStart('start', 'openai', 'gpt-5', time()),
        new ReasoningStart('reason-start', 'reason-1', time()),
        new ReasoningDelta('reason-delta', 'reason-1', 'Thinking it over.', time()),
        new ReasoningEnd('reason-end', 'reason-1', time()),
        new TextDelta('delta', 'message', 'Here you go.', time()),
        new Citation('cite', 'message', new UrlCitation('https://laravel.com', 'Docs'), time()),
        new ProviderToolEvent('provider', 'item-1', 'web_search', ['query' => 'passwords'], 'completed', time(), 'openai'),
        new StreamEnd('end', 'stop', new TextUsage(inputTokens: 12, outputTokens: 8), time()),
    ];

    Converse::agent('support', StreamingAgent::class)->connection('web');

    $frames = webSend();

    expect($frames->pluck('type')->reject(fn (string $type): bool => $type === 'CUSTOM')->values()->all())->toBe([
        'RUN_STARTED',
        'STEP_STARTED',
        'REASONING_START',
        'REASONING_MESSAGE_START',
        'REASONING_MESSAGE_CONTENT',
        'REASONING_MESSAGE_END',
        'REASONING_END',
        'TEXT_MESSAGE_START',
        'TEXT_MESSAGE_CONTENT',
        'STEP_FINISHED',
        'TEXT_MESSAGE_END',
        'RUN_FINISHED',
    ])
        ->and($frames->firstWhere('type', 'STEP_STARTED'))->toBe(['type' => 'STEP_STARTED', 'stepName' => '1'])
        ->and($frames->firstWhere('type', 'STEP_FINISHED'))->toBe(['type' => 'STEP_FINISHED', 'stepName' => '1'])
        ->and($frames->firstWhere('type', 'REASONING_MESSAGE_CONTENT')['delta'])->toBe('Thinking it over.');

    $custom = $frames->where('type', 'CUSTOM')->pluck('name');
    $finished = $frames->last();

    expect($custom)->toContain('citation')
        ->and($custom)->toContain('provider-tool')
        ->and($frames->firstWhere('name', 'citation')['value'])->toBe(['url' => 'https://laravel.com', 'title' => 'Docs'])
        ->and($frames->firstWhere('name', 'provider-tool')['value']['type'])->toBe('web_search')
        ->and($finished['metadata'])->toBe(['finishReason' => 'stop'])
        ->and($finished['usage'])->toBe([[
            'provider' => 'openai',
            'model' => 'gpt-5',
            'inputTokens' => 12,
            'outputTokens' => 8,
            'totalTokens' => 20,
            'reasoningTokens' => 0,
            'cachedInputTokens' => 0,
        ]]);
});

it('adds up the usage of every step the run took', function (): void {
    StreamingAgent::$events = [
        new StreamStart('start-1', 'openai', 'gpt-5', time()),
        new TextDelta('delta-1', 'message', 'Looking.', time()),
        new StreamEnd('end-1', 'tool_calls', new TextUsage(inputTokens: 12, outputTokens: 8), time()),
        new StreamStart('start-2', 'openai', 'gpt-5', time()),
        new TextDelta('delta-2', 'message', ' Done.', time()),
        new StreamEnd('end-2', 'stop', new TextUsage(inputTokens: 5, outputTokens: 3), time()),
    ];

    Converse::agent('support', StreamingAgent::class)->connection('web');

    $frames = webSend();
    $finished = $frames->last();

    expect($frames->where('type', 'STEP_STARTED')->pluck('stepName')->all())->toBe(['1', '2'])
        ->and($frames->where('type', 'STEP_FINISHED')->pluck('stepName')->all())->toBe(['1', '2'])
        ->and($finished['metadata'])->toBe(['finishReason' => 'stop'])
        ->and($finished['usage'][0])->toMatchArray([
            'provider' => 'openai',
            'model' => 'gpt-5',
            'inputTokens' => 17,
            'outputTokens' => 11,
            'totalTokens' => 28,
        ]);
});

it('reports a rejected tool so its result never sits unanswered', function (): void {
    StreamingAgent::$events = [
        new ToolResult(
            'result',
            new Data\ToolResult('tool-1', 'searchDocs', [], 'Rejected.', 'result-1', denied: true),
            successful: false,
            error: 'Rejected.',
            timestamp: time(),
            denied: true,
        ),
    ];

    Converse::agent('support', StreamingAgent::class)->connection('web');

    $result = webSend()->firstWhere('type', 'TOOL_CALL_RESULT');

    expect($result['content'])->toBe('Rejected.')
        ->and($result['metadata'])->toBe(['error' => 'Rejected.', 'denied' => true]);
});

it('assigns a conversation when the client has none yet', function (): void {
    Converse::bot('support', MessageHandler::class)->connection('web');

    $started = webSend(['messages' => [['id' => 'm1', 'role' => 'user', 'content' => 'hello']]])->first();

    expect($started['type'])->toBe('RUN_STARTED')
        ->and($started['threadId'])->not->toBe('')
        ->and($started['runId'])->not->toBe('');
});

it('sends a typing label as a custom event', function (): void {
    MessageHandler::$callback = function (Message $message): void {
        $message->thread()->updateStatus('Looking that up...');
        $message->thread()->send('Done');
    };

    Converse::bot('support', MessageHandler::class)->connection('web');

    expect(webSend()->firstWhere('type', 'CUSTOM'))
        ->toBe(['type' => 'CUSTOM', 'name' => 'converse.status', 'value' => ['label' => 'Looking that up...']]);
});

it('sends a card alongside the text that stands in for it', function (): void {
    MessageHandler::$callback = fn (Message $message): mixed => $message->thread()->send(
        Card::make('Deploy?')->withChildren(
            Text::make('This ships to production.'),
            Actions::make(Button::make('yes')->withLabel('Ship it')->withValue('go')->primary()),
        ),
    );

    Converse::bot('support', MessageHandler::class)->connection('web');

    $frames = webSend();
    $card = $frames->firstWhere('type', 'CUSTOM');

    expect($frames->firstWhere('type', 'TEXT_MESSAGE_CONTENT')['delta'])->toBe('Deploy?')
        ->and($card['name'])->toBe('converse.card')
        ->and($card['value']['title'])->toBe('Deploy?')
        ->and($card['value']['actions'])->toBe([
            ['id' => 'yes', 'label' => 'Ship it', 'value' => 'go', 'style' => 'primary'],
        ])
        ->and($card['value']['messageId'])->toBe($frames->last()['messageId']);
});

it('pauses the run on an approval the browser must answer', function (): void {
    Converse::agent('support', ApprovalAgent::class)->connection('web');

    $finished = webSend()->last();

    expect($finished['type'])->toBe('RUN_FINISHED')
        ->and($finished['outcome']['type'])->toBe('interrupt')
        ->and($finished['outcome']['interrupts'])->toHaveCount(1)
        ->and($finished['outcome']['interrupts'][0]['reason'])->toBe('Approval required')
        ->and($finished['outcome']['interrupts'][0]['metadata']['toolName'])->toBe('deleteDeployment')
        ->and($finished['outcome']['interrupts'][0]['toolCallId'])->toBe('tool-1');
});

it('resumes a paused run when the browser approves it', function (): void {
    Converse::agent('support', ApprovalAgent::class)->connection('web');

    $token = webSend()->last()['outcome']['interrupts'][0]['id'];

    $frames = webSend([
        'threadId' => 'c1',
        'runId' => 'r2',
        'messages' => [],
        'resume' => [['interruptId' => $token, 'status' => 'resolved', 'payload' => ['approved' => true]]],
    ]);

    expect($frames->where('type', 'TEXT_MESSAGE_CONTENT')->pluck('delta')->implode(''))
        ->toContain('Deployment deleted.');
});

it('resumes a paused run the browser answered by tool call', function (): void {
    Converse::agent('support', ApprovalAgent::class)->connection('web');

    $call = webSend()->last()['outcome']['interrupts'][0]['toolCallId'];

    $frames = webSend([
        'threadId' => 'c1',
        'runId' => 'r2',
        'messages' => [],
        'resume' => [['interruptId' => $call, 'status' => 'resolved', 'payload' => ['approved' => true]]],
    ]);

    expect($frames->where('type', 'TEXT_MESSAGE_CONTENT')->pluck('delta')->implode(''))
        ->toContain('Deployment deleted.');
});

it('answers a resolved approval without echoing the decision', function (): void {
    Converse::agent('support', ApprovalAgent::class)->connection('web');

    $token = webSend()->last()['outcome']['interrupts'][0]['id'];

    $frames = webSend([
        'threadId' => 'c1',
        'runId' => 'r2',
        'messages' => [],
        'resume' => [['interruptId' => $token, 'status' => 'resolved', 'payload' => ['approved' => true]]],
    ]);

    expect($frames->where('type', 'TEXT_MESSAGE_CONTENT')->pluck('delta')->implode(''))
        ->toBe('Deployment deleted.');
});

it('reports a failed run without naming the reason', function (): void {
    MessageHandler::$callback = function (): void {
        throw new RuntimeException('Nope');
    };

    Converse::bot('support', MessageHandler::class)->connection('web');

    expect(webSend()->last())->toBe(['type' => 'RUN_ERROR', 'message' => 'Something went wrong while handling that message.']);
});

it('names the reason a run failed while debugging', function (): void {
    config()->set('app.debug', true);

    MessageHandler::$callback = function (): void {
        throw new RuntimeException('Nope');
    };

    Converse::bot('support', MessageHandler::class)->connection('web');

    expect(webSend()->last()['message'])->toBe('Nope');
});

it('finishes a run whose message joined one already running', function (): void {
    Converse::agent('support', SupportAgent::class)->connection('web');

    app(ThreadCoordinator::class)->markScheduled(new Thread('web', 'u1:c1', bot: 'support'), 0);

    expect(webSend()->pluck('type')->all())->toBe(['RUN_STARTED', 'RUN_FINISHED']);
});

it('keeps answering when the browser sends no message id', function (): void {
    MessageHandler::$callback = fn (Message $message): mixed => $message->thread()->send('Hi there');

    Converse::bot('support', MessageHandler::class)->connection('web');

    webSend(['threadId' => 'c1', 'messages' => [['role' => 'user', 'content' => 'first']]]);

    expect(webSend(['threadId' => 'c1', 'messages' => [['role' => 'user', 'content' => 'second']]])->last()['type'])
        ->toBe('RUN_FINISHED');
});

it('writes nothing when no browser is listening to the thread', function (): void {
    Converse::bot('support', MessageHandler::class)->connection('web');

    $sent = Converse::get('support')->thread('web', 'u1:elsewhere')->send('Nobody is here');

    expect($sent->id())->not->toBeEmpty();
});

it('keeps the transcript for a browser thread', function (): void {
    MessageHandler::$callback = fn (Message $message): mixed => $message->thread()->send('Hi there');

    Converse::bot('support', MessageHandler::class)->connection('web');

    webSend();

    $messages = app(ConversationStore::class)
        ->messages(new Thread('web', 'u1:c1', bot: 'support'))
        ->map(fn (Message $message): string => $message->text());

    expect($messages->all())->toBe(['Hi there', 'hello']);
});

it('refuses a bot that is not bound to the web connection', function (): void {
    Converse::bot('support', MessageHandler::class)->connection('telegram');

    test()->actingAs(webUser())->postJson('/converse/support/web', webPrompt('hi'))->assertNotFound();
});

it('refuses an unknown bot', function (): void {
    test()->actingAs(webUser())->postJson('/converse/missing/web', webPrompt('hi'))->assertNotFound();
});

it('refuses a conversation the thread key cannot hold', function (): void {
    Converse::bot('support', MessageHandler::class)->connection('web');

    test()->actingAs(webUser())->postJson('/converse/support/web', webPrompt('hi', threadId: 'a:b'))
        ->assertStatus(422);
});

it('leaves the webhook route to the platform connections', function (): void {
    Converse::bot('support', MessageHandler::class)->connection('web');

    test()->post('/converse/support/telegram')->assertNotFound();
});
