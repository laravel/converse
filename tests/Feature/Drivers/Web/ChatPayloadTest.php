<?php

declare(strict_types=1);

use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Converse\Ai\RecordedPromptConversationStore;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;

beforeEach(function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('slack', 'web');

    $this->actingAs(new GenericUser(['id' => 7]));
});

it('hands a first visit a fresh conversation', function (): void {
    $chat = Converse::chat('support')->toArray();

    expect($chat['threadId'])->toMatch('/^[0-9a-f-]{36}$/')
        ->and($chat)->toMatchArray([
            'endpoint' => '/converse/support/web',
            'messages' => [],
            'interrupts' => [],
            'transcriptPath' => null,
            'capabilities' => ['streaming' => true, 'approvals' => true, 'retry' => true],
        ]);
});

it('hands a returning user their conversation with its transcript', function (): void {
    PersistentMemoryAgent::fake(fn (string $prompt): string => "Re: {$prompt}");

    postWebTurn('hi');
    postWebTurn('again', messageId: 'm2');

    $chat = Converse::chat('support')->toArray();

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

    postWebTurn('first', threadId: 'older');
    $this->travel(1)->minute();
    postWebTurn('second', threadId: 'newer');
    $this->travel(1)->minute();
    postWebTurn('back again', messageId: 'm2', threadId: 'older');

    expect(Converse::chat('support')->toArray()['threadId'])->toBe('older');
});

it('passes over a newer run on a thread without an agent conversation', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    postWebTurn('hi', threadId: 'older');
    app(RunStore::class)->claim(webThread()->withId('newer'), 'run-newer', 60);

    expect(Converse::chat('support')->toArray()['threadId'])->toBe('older');
});

it('finds the conversation of an agent resolved from the message', function (): void {
    Converse::agent('resolved', fn (Message $message): PersistentMemoryAgent => new PersistentMemoryAgent)->connection('web');
    PersistentMemoryAgent::fake(['Hello!']);

    postWebTurn('hi', 'resolved')->assertAccepted();

    expect(Converse::chat('resolved')->toArray()['threadId'])->toBe('thread-1');
});

it('starts a new conversation when asked', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    postWebTurn('hi');

    $chat = Converse::chat('support', new: true)->toArray();

    expect($chat['threadId'])->not->toBe('thread-1')
        ->and($chat['messages'])->toBeEmpty();
});

it("never hands one user another user's conversation", function (): void {
    PersistentMemoryAgent::fake(['Secret answer']);

    postWebTurn('secret');

    $this->actingAs(new GenericUser(['id' => 8]));

    $chat = Converse::chat('support')->toArray();

    expect($chat['threadId'])->not->toBe('thread-1')
        ->and($chat['messages'])->toBeEmpty();
});

it('uses the named web connection', function (): void {
    config()->set('converse.connections.admin', ['driver' => 'web', 'middleware' => ['web']]);

    reregisterWebRoutes();

    Converse::agent('support', PersistentMemoryAgent::class)->connection('admin');

    expect(Converse::chat('support', connection: 'admin')->toArray()['endpoint'])->toBe('/converse/support/admin');
});

it('requires a signed in user unless guests are allowed', function (array $middleware): void {
    config()->set('converse.connections.web.middleware', $middleware);

    $this->app['auth']->forgetGuards();
    $this->app['request']->setLaravelSession($this->app['session.store']);

    Converse::chat('support')->toArray();
})->with([
    'connection with auth middleware' => [['web', 'auth']],
    'connection without auth middleware' => [['web']],
])->throws(AuthenticationException::class);

it('hands a guest a session chat when the connection allows guests', function (): void {
    config()->set('converse.connections.web.guests', true);

    $this->app['auth']->forgetGuards();
    $this->app['request']->setLaravelSession($this->app['session.store']);

    expect(Converse::chat('support')->toArray()['threadId'])->toMatch('/^[0-9a-f-]{36}$/');
});

it('hands a signed in user the resolver leaves unresolved a session chat when guests are allowed', function (): void {
    config()->set('converse.connections.web.guests', true);

    Converse::resolveUsersUsing(fn (Request $request): null => null);

    $this->app['request']->setLaravelSession($this->app['session.store']);

    expect(Converse::chat('support')->toArray()['threadId'])->toMatch('/^[0-9a-f-]{36}$/');
});

it('requires the bot to have a web connection', function (): void {
    Converse::agent('slack-only', PersistentMemoryAgent::class)->connection('slack');

    Converse::chat('slack-only')->toArray();
})->throws(InvalidBotException::class, 'Bot [slack-only] has no web connection.');

it('refuses a named connection that is not a web connection', function (): void {
    Converse::chat('support', connection: 'slack')->toArray();
})->throws(InvalidBotException::class, 'Bot [support] has no web connection named [slack].');

it('reads the transcript from a conversation store that cannot page', function (): void {
    PersistentMemoryAgent::fake(fn (string $prompt): string => "Re: {$prompt}");

    postWebTurn('hi');

    $store = app(ConversationStore::class);
    app()->instance(ConversationStore::class, new RecordedPromptConversationStore($store, 'unused', 'unused', 'unused'));

    expect(collect(Converse::chat('support')->toArray()['messages'])->pluck('content')->all())->toBe(['hi', 'Re: hi']);
});

it('hands a first visit an empty transcript when the conversation store cannot page', function (): void {
    app()->instance(ConversationStore::class, new RecordedPromptConversationStore(app(ConversationStore::class), 'unused', 'unused', 'unused'));

    expect(Converse::chat('support')->toArray())->toMatchArray(['messages' => [], 'interrupts' => []]);
});
