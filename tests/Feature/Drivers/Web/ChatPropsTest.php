<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Inertia\ServiceProvider as InertiaServiceProvider;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Drivers\Web\ChatProps;
use Laravel\Converse\Drivers\Web\InertiaChatProps;
use Laravel\Converse\Drivers\Web\WebChat;
use Laravel\Converse\Drivers\Web\WebDriver;
use Laravel\Converse\Exceptions\ConverseException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\BasicConversationStore;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

beforeEach(function (): void {
    DirectMessageHandler::$callback = fn (Message $message): SentMessage => $message->thread()->send("Re: {$message->text()}");

    Converse::bot('helper', DirectMessageHandler::class)->connection('web');
    Converse::agent('support', PersistentMemoryAgent::class)->handler(PagedCommandsBot::class)->connection('web');

    PersistentMemoryAgent::fake(fn (string $prompt): string => "Re: {$prompt}");

    $this->app->register(InertiaServiceProvider::class);

    Route::get('chat/{bot}', fn (string $bot) => Inertia::render('Chat', [
        'assistant' => Converse::chat($bot, new: request()->boolean('new'))->perPage(2),
    ]));

    $this->actingAs(new GenericUser(['id' => 7]));
});

it('renders Inertia pages with the Inertia chat props', function (): void {
    expect(Converse::chat('helper'))->toBeInstanceOf(InertiaChatProps::class);
});

it('hands an application without Inertia plain chat props', function (): void {
    $this->app->bind(WebChat::class, PlainWebChat::class);

    expect(Converse::chat('helper'))->toBeInstanceOf(ChatProps::class)->not->toBeInstanceOf(InertiaChatProps::class);
});

it('hands a handler bot the payload as an array', function (): void {
    postWebTurn('first', 'helper');

    $chat = Converse::chat('helper')->toArray();

    expect(array_keys($chat))->toBe(['threadId', 'offset', 'endpoint', 'streamEndpoint', 'messages', 'interrupts', 'transcriptPath', 'capabilities', 'attachments'])
        ->and($chat)->toMatchArray([
            'threadId' => 'thread-1',
            'endpoint' => '/converse/helper/web',
            'interrupts' => [],
            'transcriptPath' => null,
            'capabilities' => ['streaming' => true],
        ])
        ->and($chat['offset'])->toBeInt()
        ->and(collect($chat['messages'])->pluck('content')->all())->toBe(['first', 'Re: first']);
});

it('hands an agent bot the payload as an array', function (): void {
    postWebTurn('first');

    expect(array_keys(Converse::chat('support')->toArray()))->toBe(['threadId', 'offset', 'endpoint', 'streamEndpoint', 'messages', 'interrupts', 'transcriptPath', 'capabilities', 'attachments'])
        ->and(Converse::chat('support')->toArray())->toMatchArray([
            'threadId' => 'thread-1',
            'transcriptPath' => null,
            'capabilities' => ['streaming' => true, 'approvals' => true, 'retry' => true],
        ]);
});

it('hands the page the upload policy, so the browser may refuse a file before sending it', function (): void {
    config()->set('converse.attachments.max_files', 3);
    config()->set('converse.attachments.max_bytes', 2048);
    config()->set('converse.attachments.mime_types', ['image/*', 'application/pdf']);

    expect(Converse::chat('support')->toArray()['attachments'])->toBe([
        'maxFiles' => 3,
        'maxBytes' => 2048,
        'mimeTypes' => ['image/*', 'application/pdf'],
    ]);
});

it('serializes the payload to JSON', function (): void {
    postWebTurn('first', 'helper');

    $chat = Converse::chat('helper');

    expect(json_decode(json_encode($chat, JSON_THROW_ON_ERROR), true))->toBe($chat->toArray())
        ->and(json_decode($chat->toJson(), true))->toBe($chat->toArray());
});

it('limits the array payload to the newest page, oldest first', function (): void {
    seedHandlerTurns(3);

    expect(collect(Converse::chat('helper')->perPage(3)->toArray()['messages'])->pluck('content')->all())->toBe(['Re: turn 2', 'turn 3', 'Re: turn 3']);
});

it('leaves the props it derives a page size from untouched', function (): void {
    seedHandlerTurns(3);

    $chat = Converse::chat('helper');

    $chat->perPage(1);

    expect($chat->toArray()['messages'])->toHaveCount(6);
});

it('names the transcript path after the prop the chat is rendered as', function (): void {
    $page = inertiaChat('helper')->assertOk()->json();

    expect($page['props']['assistant']['transcriptPath'])->toBe('assistant.messages')
        ->and($page['props']['assistant']['messages'])->toBe(['data' => []])
        ->and($page['scrollProps']['assistant.messages'])->toMatchArray(['pageName' => 'assistant_cursor', 'previousPage' => null, 'nextPage' => null, 'currentPage' => 1]);
});

it('pages a handler transcript newest first with a cursor', function (): void {
    seedHandlerTurns(3);

    expect(scrolledPages('helper'))->toBe([
        ['Re: turn 3', 'turn 3'],
        ['Re: turn 2', 'turn 2'],
        ['Re: turn 1', 'turn 1'],
    ]);
});

it('pages an agent transcript merged with its commands newest first with a cursor', function (): void {
    postWebTurn('one', messageId: 'a1');
    $this->travel(1)->second();
    postWebTurn('/help billing', messageId: 'c1');
    $this->travel(1)->second();
    postWebTurn('two', messageId: 'a2');

    expect(scrolledPages('support'))->toBe([
        ['Re: two', 'two'],
        ['Command help with billing.', '/help billing'],
        ['Re: one', 'one'],
    ]);
});

it('hands an older page the web searches, citations and usage its answers streamed', function (): void {
    postWebTurn('one', messageId: 'a1');
    $this->travel(1)->second();
    postWebTurn('two', messageId: 'a2');

    storeWebSearchAnswer('Re: one');

    $first = inertiaChat('support')->json();
    $older = inertiaChat('support', cursor: $first['scrollProps']['assistant.messages']['nextPage'])->json();
    $answer = collect($older['props']['assistant']['messages']['data'])->firstWhere('role', 'assistant');

    expect($answer['content'])->toBe('Re: one')
        ->and($answer['parts'])->toBe(webSearchAnswerParts())
        ->and($answer['usage'])->toBe(webSearchAnswerUsage());
});

it('answers an older page with only its messages', function (): void {
    seedHandlerTurns(3);

    $first = inertiaChat('helper')->json();
    $older = inertiaChat('helper', cursor: $first['scrollProps']['assistant.messages']['nextPage'])->json();

    expect($older['props']['assistant'])->toHaveKeys(['messages'])->toHaveCount(1)
        ->and($older['scrollProps']['assistant.messages']['currentPage'])->toBe($first['scrollProps']['assistant.messages']['nextPage'])
        ->and($older['mergeProps'])->toBe(['assistant.messages.data']);
});

it('opens on the newest page for a cursor outside an infinite scroll request', function (): void {
    seedHandlerTurns(3);

    $cursor = inertiaChat('helper')->json('scrollProps')['assistant.messages']['nextPage'];
    $page = test()->get("/chat/helper?assistant_cursor={$cursor}", ['X-Inertia' => 'true'])->assertOk()->json();

    expect($page['props']['assistant'])->toHaveKeys(['threadId', 'offset', 'endpoint', 'transcriptPath', 'capabilities'])
        ->and(collect($page['props']['assistant']['messages']['data'])->pluck('content')->all())->toBe(['Re: turn 3', 'turn 3']);
});

it('pages the thread the cursor came from, even when another thread is newer', function (): void {
    seedHandlerTurns(3);

    $first = inertiaChat('helper')->json();

    $this->travel(1)->second();
    postWebTurn('other tab', 'helper', 'o1', 'thread-2');

    $older = inertiaChat('helper', cursor: $first['scrollProps']['assistant.messages']['nextPage'])->json();

    expect(collect($older['props']['assistant']['messages']['data'])->pluck('content')->all())->toBe(['Re: turn 2', 'turn 2'])
        ->and($older['scrollProps']['assistant.messages']['nextPage'])->not->toBeNull();
});

it('pages the agent thread the cursor came from, even when another thread is newer', function (): void {
    postWebTurn('one', messageId: 'a1');
    $this->travel(1)->second();
    postWebTurn('two', messageId: 'a2');

    $first = inertiaChat('support')->json();

    $this->travel(1)->second();
    postWebTurn('other tab', messageId: 'o1', threadId: 'thread-2');

    $older = inertiaChat('support', cursor: $first['scrollProps']['assistant.messages']['nextPage'])->json();

    expect(collect($older['props']['assistant']['messages']['data'])->pluck('content')->all())->toBe(['Re: one', 'one']);
});

it('pages the current thread for a cursor naming a thread id the web driver rejects', function (): void {
    seedHandlerTurns(3);

    $first = inertiaChat('helper')->json();
    $cursor = Cursor::fromEncoded($first['scrollProps']['assistant.messages']['nextPage']);
    $forged = new Cursor(['thread' => '../thread-1', 'message' => $cursor->parameter('message')])->encode();

    $older = inertiaChat('helper', cursor: $forged)->json();

    expect(collect($older['props']['assistant']['messages']['data'])->pluck('content')->all())->toBe(['Re: turn 2', 'turn 2']);
});

it('reads the thread id the chat shows', function (): void {
    postWebTurn('first', 'helper');

    $chat = Converse::chat('helper');

    expect($chat->threadId())->toBe('thread-1')
        ->and(Converse::chat('helper', new: true)->threadId())->not->toBe('thread-1')->toMatch('/^'.WebDriver::ID_PATTERN.'$/');
});

it('opens an older handler thread by its id', function (): void {
    postWebTurn('first', 'helper');
    $this->travel(1)->second();
    postWebTurn('second', 'helper', 'm2', 'thread-2');

    $chat = Converse::chat('helper', thread: 'thread-1');

    expect($chat->threadId())->toBe('thread-1')
        ->and(collect($chat->toArray()['messages'])->pluck('content')->all())->toBe(['first', 'Re: first']);
});

it('opens an older agent thread by its id', function (): void {
    postWebTurn('first');
    $this->travel(1)->second();
    postWebTurn('second', messageId: 'm2', threadId: 'thread-2');

    $chat = Converse::chat('support', thread: 'thread-1');

    expect($chat->threadId())->toBe('thread-1')
        ->and(collect($chat->toArray()['messages'])->pluck('content')->all())->toBe(['first', 'Re: first']);
});

it("refuses to open another user's thread", function (string $bot): void {
    postWebTurn('first', $bot);

    $this->actingAs(new GenericUser(['id' => 8]));

    Converse::chat($bot, thread: 'thread-1');
})->with(['helper', 'support'])->throws(NotFoundHttpException::class);

it("opens a guest's thread only for the session that started it", function (): void {
    config()->set('converse.connections.web.guests', true);

    $this->app['auth']->forgetGuards();
    $this->app['request']->setLaravelSession($this->app['session.store']);

    $this->withSession(['converse.session' => 'visitor-a']);

    postWebTurn('first', 'helper')->assertAccepted();

    expect(Converse::chat('helper', thread: 'thread-1')->threadId())->toBe('thread-1');

    $this->withSession(['converse.session' => 'visitor-b']);

    expect(fn (): ChatProps => Converse::chat('helper', thread: 'thread-1'))->toThrow(NotFoundHttpException::class);
});

it('opens a thread on the named web connection only', function (): void {
    config()->set('converse.connections.admin', ['driver' => 'web', 'middleware' => ['web']]);

    reregisterWebRoutes();

    Converse::bot('helper', DirectMessageHandler::class)->connection('web', 'admin');

    $this->postJson('/converse/helper/admin', webTurnPayload('first'))->assertAccepted();

    expect(Converse::chat('helper', connection: 'admin', thread: 'thread-1')->threadId())->toBe('thread-1')
        ->and(fn (): ChatProps => Converse::chat('helper', thread: 'thread-1'))->toThrow(NotFoundHttpException::class);
});

it('refuses to open a thread that does not exist', function (): void {
    Converse::chat('helper', thread: 'thread-1');
})->throws(NotFoundHttpException::class);

it("lists the user's handler threads, newest activity first", function (): void {
    postWebTurn('first', 'helper');
    $this->travel(1)->second();
    postWebTurn('second', 'helper', 'm2', 'thread-2');
    $this->travel(1)->second();
    postWebTurn('again', 'helper', 'm3');

    expect(Converse::chats('helper')->map->id()->all())->toBe(['thread-1', 'thread-2']);
});

it("lists the user's agent threads, newest activity first", function (): void {
    postWebTurn('first');
    $this->travel(1)->second();
    postWebTurn('second', messageId: 'm2', threadId: 'thread-2');
    $this->travel(1)->second();
    postWebTurn('again', messageId: 'm3');

    expect(Converse::chats('support')->map->id()->all())->toBe(['thread-1', 'thread-2']);
});

it("lists only the user's own threads of the bot", function (): void {
    postWebTurn('first', 'helper');
    postWebTurn('other bot');

    $this->actingAs(new GenericUser(['id' => 8]));
    postWebTurn('other user', 'helper', 'm2', 'thread-2');

    expect(Converse::chats('helper')->map->id()->all())->toBe(['thread-2']);
});

it('refuses to open a new thread and an existing thread at once', function (): void {
    Converse::chat('helper', new: true, thread: 'thread-1');
})->throws(ConverseException::class, 'A chat may not open a new thread and an existing thread at once.');

it('hands a new conversation an empty first page', function (): void {
    seedHandlerTurns(3);

    $page = inertiaChat('helper', new: true)->json();

    expect($page['props']['assistant']['messages'])->toBe(['data' => []])
        ->and($page['props']['assistant']['threadId'])->not->toBe('thread-1')
        ->and($page['scrollProps']['assistant.messages']['nextPage'])->toBeNull();
});

it('treats a cursor it cannot read as the newest page', function (): void {
    seedHandlerTurns(2);

    $page = inertiaChat('helper', cursor: 'not-a-cursor')->json();

    expect(collect($page['props']['assistant']['messages']['data'])->pluck('content')->all())->toBe(['Re: turn 2', 'turn 2']);
});

it('ignores a cursor the page carries for another paginator', function (): void {
    postWebTurn('one', messageId: 'a1');

    $page = test()->get('/chat/support?cursor='.new Cursor(['id' => 'unrelated'])->encode(), ['X-Inertia' => 'true'])->assertOk()->json();

    expect(collect($page['props']['assistant']['messages']['data'])->pluck('content')->all())->toBe(['Re: one', 'one']);
});

it('has no older page for a conversation store that cannot page', function (): void {
    postWebTurn('one', messageId: 'a1');
    postWebTurn('two', messageId: 'a2');

    app()->instance(ConversationStore::class, new BasicConversationStore(app(ConversationStore::class)));

    $first = inertiaChat('support')->json();
    $older = inertiaChat('support', cursor: new Cursor(['agent' => 'anything'])->encode())->json();

    expect($first['props']['assistant']['messages']['data'])->toHaveCount(2)
        ->and($first['scrollProps']['assistant.messages']['nextPage'])->toBeNull()
        ->and($older['props']['assistant']['messages']['data'])->toBe([]);
});

function seedHandlerTurns(int $turns): void
{
    foreach (range(1, $turns) as $turn) {
        postWebTurn("turn {$turn}", 'helper', "m{$turn}");

        test()->travel(1)->second();
    }
}

function inertiaChat(string $bot, ?string $cursor = null, bool $new = false): TestResponse
{
    $query = http_build_query(array_filter(['assistant_cursor' => $cursor, 'new' => $new]));

    return test()->get("/chat/{$bot}?{$query}", array_filter([
        'X-Inertia' => 'true',
        'X-Inertia-Partial-Component' => $cursor === null ? null : 'Chat',
        'X-Inertia-Partial-Data' => $cursor === null ? null : 'assistant.messages',
        'X-Inertia-Infinite-Scroll-Merge-Intent' => $cursor === null ? null : 'append',
    ]));
}

/**
 * @return list<list<string>>
 */
function scrolledPages(string $bot): array
{
    $pages = [];
    $cursor = null;

    do {
        $page = inertiaChat($bot, $cursor)->assertOk()->json();

        $pages[] = collect($page['props']['assistant']['messages']['data'])->pluck('content')->all();

        $cursor = $page['scrollProps']['assistant.messages']['nextPage'];
    } while ($cursor !== null && count($pages) < 10);

    return $pages;
}

class PlainWebChat extends WebChat
{
    protected function rendersWithInertia(): bool
    {
        return false;
    }
}

class PagedCommandsBot implements HandlesCommands
{
    public function handleCommand(Command $command): void
    {
        $command->thread()->send("Command help with {$command->text()}.");
    }
}
