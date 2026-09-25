<?php

declare(strict_types=1);

use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\GenericUser;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Converse\Ai\RecordedPromptConversationStore;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;

beforeEach(function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('slack', 'web');
});

function sendAs(int $user, string $text, string $threadId): void
{
    test()->actingAs(new GenericUser(['id' => $user]))->post('/converse/support/web', [
        'threadId' => $threadId,
        'messages' => [['id' => 'm1', 'role' => 'user', 'content' => $text]],
    ]);
}

it('hands a first visit a fresh conversation', function (): void {
    $this->actingAs(new GenericUser(['id' => 7]));

    $chat = Converse::chat('support');

    expect($chat['threadId'])->toMatch('/^[0-9a-f-]{36}$/')
        ->and($chat)->toMatchArray([
            'endpoint' => '/converse/support/web',
            'messages' => [],
            'interrupts' => [],
            'transcriptPath' => null,
            'capabilities' => ['streaming' => true, 'approvals' => true],
        ]);
});

it('hands a returning user their conversation with its transcript', function (): void {
    PersistentMemoryAgent::fake(fn (string $prompt): string => "Re: {$prompt}");

    sendAs(7, 'hi', 'thread-1');
    sendAs(7, 'again', 'thread-1');

    $chat = Converse::chat('support');

    expect($chat['threadId'])->toBe('thread-1')
        ->and(collect($chat['messages'])->map(fn (array $message): array => [$message['role'], $message['content']])->all())->toBe([
            ['user', 'hi'],
            ['assistant', 'Re: hi'],
            ['user', 'again'],
            ['assistant', 'Re: again'],
        ]);
});

it('picks the most recently active conversation', function (): void {
    PersistentMemoryAgent::fake(['One', 'Two', 'Three']);

    sendAs(7, 'first', 'older');
    $this->travel(1)->minute();
    sendAs(7, 'second', 'newer');
    $this->travel(1)->minute();
    sendAs(7, 'back again', 'older');

    expect(Converse::chat('support')['threadId'])->toBe('older');
});

it('finds the conversation of an agent resolved from the message', function (): void {
    Converse::agent('resolved', fn (Message $message): PersistentMemoryAgent => new PersistentMemoryAgent)->connection('web');
    PersistentMemoryAgent::fake(['Hello!']);

    $this->actingAs(new GenericUser(['id' => 7]))->post('/converse/resolved/web', [
        'threadId' => 'thread-1',
        'messages' => [['id' => 'm1', 'role' => 'user', 'content' => 'hi']],
    ])->assertAccepted();

    expect(Converse::chat('resolved')['threadId'])->toBe('thread-1');
});

it('starts a new conversation when asked', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    sendAs(7, 'hi', 'thread-1');

    $chat = Converse::chat('support', new: true);

    expect($chat['threadId'])->not->toBe('thread-1')
        ->and($chat['messages'])->toBe([]);
});

it("never hands one user another user's conversation", function (): void {
    PersistentMemoryAgent::fake(['Secret answer']);

    sendAs(7, 'secret', 'thread-1');

    $this->actingAs(new GenericUser(['id' => 8]));

    $chat = Converse::chat('support');

    expect($chat['threadId'])->not->toBe('thread-1')
        ->and($chat['messages'])->toBe([]);
});

it('uses the named web connection', function (): void {
    config()->set('converse.connections.admin', ['driver' => 'web', 'middleware' => ['web']]);

    reregisterWebRoutes();

    Converse::agent('support', PersistentMemoryAgent::class)->connection('admin');

    $this->actingAs(new GenericUser(['id' => 7]));

    expect(Converse::chat('support', connection: 'admin')['endpoint'])->toBe('/converse/support/admin');
});

it('requires a signed in user', function (): void {
    Converse::chat('support');
})->throws(AuthenticationException::class);

it('requires the bot to have a web connection', function (): void {
    Converse::agent('slack-only', PersistentMemoryAgent::class)->connection('slack');

    $this->actingAs(new GenericUser(['id' => 7]));

    Converse::chat('slack-only');
})->throws(InvalidBotException::class, 'Bot [slack-only] has no web connection.');

it('refuses a named connection that is not a web connection', function (): void {
    $this->actingAs(new GenericUser(['id' => 7]));

    Converse::chat('support', connection: 'slack');
})->throws(InvalidBotException::class, 'Bot [support] has no web connection named [slack].');

it('reads the transcript from a conversation store that cannot page', function (): void {
    PersistentMemoryAgent::fake(fn (string $prompt): string => "Re: {$prompt}");

    sendAs(7, 'hi', 'thread-1');

    $store = app(ConversationStore::class);
    app()->instance(ConversationStore::class, new RecordedPromptConversationStore($store, 'unused', 'unused', 'unused'));

    expect(collect(Converse::chat('support')['messages'])->pluck('content')->all())->toBe(['hi', 'Re: hi']);
});

it('hands a first visit an empty transcript when the conversation store cannot page', function (): void {
    $this->actingAs(new GenericUser(['id' => 7]));

    app()->instance(ConversationStore::class, new RecordedPromptConversationStore(app(ConversationStore::class), 'unused', 'unused', 'unused'));

    expect(Converse::chat('support'))->toMatchArray(['messages' => [], 'interrupts' => []]);
});
