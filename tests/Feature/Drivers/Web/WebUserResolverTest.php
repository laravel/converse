<?php

declare(strict_types=1);

use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Converse\Ai\AgentParticipant;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    PersistentMemoryAgent::fake(['Hello!', 'Again!']);
    DirectMessageHandler::$callback = null;

    $this->app['auth']->forgetGuards();

    config()->set('converse.connections.web.middleware', ['web']);
    config()->set('converse.connections.web.guests', true);

    reregisterWebRoutes();
});

it('refuses a visitor on a connection that does not allow guests', function (): void {
    config()->set('converse.connections.web.guests', false);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    postWebTurn()->assertUnauthorized();

    expect(ThreadModel::query()->count())->toBe(0)
        ->and(fn (): array => Converse::chat('support')->toArray())->toThrow(AuthenticationException::class);
});

it('refuses a visitor the stream and cancel routes when guests are not allowed', function (string $method, string $uri): void {
    config()->set('converse.connections.web.guests', false);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->json($method, $uri)->assertUnauthorized();
})->with([
    'stream' => ['GET', '/converse/support/web/thread-1/stream?offset=0&follow=0'],
    'cancel' => ['POST', '/converse/support/web/thread-1/runs/run-1/cancel'],
]);

it('refuses a visitor on a web connection configured without the guests option', function (): void {
    config()->set('converse.connections.portal', ['driver' => 'web', 'middleware' => ['web']]);

    reregisterWebRoutes();

    Converse::agent('support', PersistentMemoryAgent::class)->connection('portal');

    $this->postJson('/converse/support/portal', webTurnPayload())->assertUnauthorized();
});

it('lets a bot allow guests on every web connection it is bound to', function (): void {
    config()->set('converse.connections.web.guests', false);
    config()->set('converse.connections.portal', ['driver' => 'web', 'middleware' => ['web']]);

    reregisterWebRoutes();

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web', 'portal')->allowGuests();

    postWebTurn()->assertAccepted();
    $this->postJson('/converse/support/portal', webTurnPayload(messageId: 'm2', threadId: 'thread-2'))->assertAccepted();

    expect(ThreadModel::query()->pluck('connection')->sort()->values()->all())->toBe(['portal', 'web']);
});

it('lets a bot allow guests on a connection that does not', function (): void {
    config()->set('converse.connections.web.guests', false);

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web')->allowGuests();

    postWebTurn()->assertAccepted();

    expect(ThreadModel::query()->sole()->channel)->toBe('session:'.session('converse.session'));
});

it('lets a bot refuse guests on a connection that allows them', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web')->allowGuests(false);

    postWebTurn()->assertUnauthorized();

    expect(ThreadModel::query()->count())->toBe(0);
});

it('stores the resolved user as the conversation participant', function (): void {
    $connections = [];

    Converse::resolveUsersUsing(function (Request $request, string $connection) use (&$connections): GenericUser {
        $connections[] = $connection;

        return new GenericUser(['id' => 42]);
    });
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]));

    postWebTurn()->assertAccepted();

    $conversation = DB::table('agent_conversations')->sole();

    expect($conversation->participant_type)->toBe(GenericUser::class)
        ->and($conversation->participant_id)->toBe(42)
        ->and(ThreadModel::query()->sole()->channel)->toBe(GenericUser::class.':42')
        ->and(array_unique($connections))->toBe(['web']);
});

it("defaults to the user the application's auth resolver returns", function (): void {
    $this->app['auth']->resolveUsersUsing(fn (): GenericUser => new GenericUser(['id' => 42]));

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    postWebTurn()->assertAccepted();

    expect(ThreadModel::query()->sole()->channel)->toBe(GenericUser::class.':42')
        ->and(Converse::chat('support')->toArray()['threadId'])->toBe('thread-1');
});

it('accepts a signed in user on a connection that keeps the auth middleware', function (): void {
    config()->set('converse.connections.web.middleware', ['web', 'auth']);
    config()->set('converse.connections.web.guests', false);

    reregisterWebRoutes();

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]));

    postWebTurn()->assertAccepted();

    expect(ThreadModel::query()->sole()->channel)->toBe(GenericUser::class.':7');
});

it('prefers the resolver over the connection guard', function (): void {
    config()->set('auth.guards.admin', ['driver' => 'session', 'provider' => 'users']);
    config()->set('converse.connections.web.guard', 'admin');

    Converse::resolveUsersUsing(fn (Request $request): GenericUser => new GenericUser(['id' => 9]));
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->app['auth']->guard('admin')->setUser(new GenericUser(['id' => 42]));

    postWebTurn()->assertAccepted();

    expect(ThreadModel::query()->sole()->channel)->toBe(GenericUser::class.':9');
});

it('runs a turn without a resolved user as the thread', function (): void {
    Converse::resolveUsersUsing(fn (Request $request): null => null);
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]));

    postWebTurn()->assertAccepted();

    $thread = ThreadModel::query()->sole();
    $conversation = DB::table('agent_conversations')->sole();

    expect($thread->channel)->toBe('session:'.session('converse.session'))
        ->and($conversation->participant_type)->toBe(AgentParticipant::class)
        ->and($conversation->participant_id)->toBe($thread->getKey());

    PersistentMemoryAgent::assertPrompted('Hi there');
});

it('keeps a visitor on the same thread across turns', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    postWebTurn('hello')->assertAccepted();
    postWebTurn('again', messageId: 'm2')->assertAccepted();

    expect(ThreadModel::query()->count())->toBe(1)
        ->and(DB::table('agent_conversations')->count())->toBe(1)
        ->and(DB::table('agent_conversation_messages')->count())->toBe(4);
});

it('keeps two visitors on the same thread id apart', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    postWebTurn('secret')->assertAccepted();

    session()->forget('converse.session');

    postWebTurn('show me', messageId: 'm2')->assertAccepted();

    expect(ThreadModel::query()->pluck('channel')->unique())->toHaveCount(2)
        ->and(DB::table('agent_conversations')->count())->toBe(2);
});

it('hands a handler bot an anonymous user for a visitor', function (): void {
    $user = null;

    DirectMessageHandler::$callback = function (Message $message) use (&$user): SentMessage {
        $user = $message->user();

        return $message->thread()->send('Hello.');
    };

    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    postWebTurn('hello', 'helper')->assertAccepted();

    expect($user->isAnonymous())->toBeTrue();
});

it("resumes a visitor's thread in the chat props", function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    postWebTurn('first')->assertAccepted();

    $chat = Converse::chat('support')->toArray();

    expect($chat['threadId'])->toBe('thread-1')
        ->and(collect($chat['messages'])->pluck('content')->all())->toBe(['first', 'Hello!']);
});

it('resolves the user from the connection guard on the page and on its requests', function (): void {
    config()->set('auth.guards.admin', ['driver' => 'session', 'provider' => 'users']);
    config()->set('converse.connections.web.guests', false);
    config()->set('converse.connections.web.guard', 'admin');

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->app['auth']->guard('web')->setUser(new GenericUser(['id' => 7]));
    $this->app['auth']->guard('admin')->setUser(new GenericUser(['id' => 42]));

    postWebTurn()->assertAccepted();

    expect(ThreadModel::query()->sole()->channel)->toBe(GenericUser::class.':42')
        ->and(Converse::chat('support')->toArray()['threadId'])->toBe('thread-1');
});

it('resolves the connection guard user on the page before any turn', function (): void {
    config()->set('auth.guards.admin', ['driver' => 'session', 'provider' => 'users']);
    config()->set('converse.connections.web.guests', false);
    config()->set('converse.connections.web.guard', 'admin');

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->app['auth']->guard('admin')->setUser(new GenericUser(['id' => 42]));

    expect(Converse::chat('support')->toArray()['threadId'])->toMatch('/^[0-9a-f-]{36}$/');
});

it('refuses a user signed in only on another guard than the connection guard', function (): void {
    config()->set('auth.guards.admin', ['driver' => 'session', 'provider' => 'users']);
    config()->set('converse.connections.web.guests', false);
    config()->set('converse.connections.web.guard', 'admin');

    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->app['auth']->guard('web')->setUser(new GenericUser(['id' => 7]));

    postWebTurn()->assertUnauthorized();

    expect(ThreadModel::query()->count())->toBe(0)
        ->and(fn (): array => Converse::chat('support')->toArray())->toThrow(AuthenticationException::class);
});

it('hands the resolver the name of each web connection', function (): void {
    config()->set('converse.connections.portal', ['driver' => 'web', 'middleware' => ['web']]);

    reregisterWebRoutes();

    $connections = [];

    Converse::resolveUsersUsing(function (Request $request, string $connection) use (&$connections): GenericUser {
        $connections[] = $connection;

        return new GenericUser(['id' => 42]);
    });
    Converse::agent('support', PersistentMemoryAgent::class)->connection('portal');

    $this->actingAs(new GenericUser(['id' => 7]));

    $this->postJson('/converse/support/portal', webTurnPayload())->assertAccepted();

    expect(Converse::chat('support', connection: 'portal')->toArray()['threadId'])->toBe('thread-1')
        ->and(array_unique($connections))->toBe(['portal']);
});

it('streams a thread only to the visitor who owns it', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->withSession(['converse.session' => 'visitor-a']);

    postWebTurn('secret')->assertAccepted();

    $this->withSession(['converse.session' => 'visitor-b']);

    $theirs = $this->get('/converse/support/web/thread-1/stream?offset=0&follow=0')->streamedContent();

    $this->withSession(['converse.session' => 'visitor-a']);

    $own = $this->get('/converse/support/web/thread-1/stream?offset=0&follow=0')->streamedContent();

    expect($own)->toContain('secret')
        ->and($theirs)->not->toContain('secret');
});

it('cancels a run only for the visitor who owns it', function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    app(RunStore::class)->claim(new Thread('web', 'session:visitor-a', 'thread-1', directMessage: true, bot: 'support'), 'run-1', 630);

    $this->withSession(['converse.session' => 'visitor-b']);

    $this->postJson('/converse/support/web/thread-1/runs/run-1/cancel')->assertOk()->assertExactJson(['status' => 'no_active_run']);

    $this->withSession(['converse.session' => 'visitor-a']);

    $this->postJson('/converse/support/web/thread-1/runs/run-1/cancel')->assertStatus(202);
});

it('hands a handler bot the resolved user', function (Closure $resolve, string $id, string $channel): void {
    $user = null;

    DirectMessageHandler::$callback = function (Message $message) use (&$user): SentMessage {
        $user = $message->user();

        return $message->thread()->send('Hello.');
    };

    Converse::resolveUsersUsing($resolve);
    Converse::bot('helper', DirectMessageHandler::class)->connection('web');

    postWebTurn('hello', 'helper')->assertAccepted();

    expect($user->id())->toBe($id)
        ->and($user->name())->toBe('Taylor')
        ->and(ThreadModel::query()->sole()->channel)->toBe($channel);
})->with([
    'model without an auth identifier' => [fn (): WebTeamMember => new WebTeamMember(5, 'Taylor'), '5', WebTeamMember::class.':5'],
    'model converting itself' => [fn (): ConvertingWebTeamMember => new ConvertingWebTeamMember(5, 'Taylor'), 'member-5', ConvertingWebTeamMember::class.':5'],
    'authenticatable keyed apart from its identifier' => [fn (): UuidWebUser => new UuidWebUser(['id' => 7, 'uuid' => 'user-uuid', 'name' => 'Taylor']), 'user-uuid', UuidWebUser::class.':7'],
]);

class WebTeamMember
{
    public function __construct(public int $id, public string $name) {}
}

class ConvertingWebTeamMember extends WebTeamMember
{
    public function toConverseUser(): User
    {
        return new User(id: "member-{$this->id}", name: $this->name);
    }
}

class UuidWebUser extends GenericUser
{
    public function getAuthIdentifierName(): string
    {
        return 'uuid';
    }
}
