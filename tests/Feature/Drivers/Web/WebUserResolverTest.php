<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Converse\Ai\AgentParticipant;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Drivers\Web\WebDriver;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;

beforeEach(function (): void {
    PersistentMemoryAgent::fake(['Hello!', 'Again!']);
    DirectMessageHandler::$callback = null;

    $this->app['auth']->forgetGuards();

    config()->set('converse.connections.web.middleware', ['web']);

    reregisterWebRoutes();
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

it('runs a turn without a resolved user as the thread', function (): void {
    Converse::resolveUsersUsing(fn (Request $request): null => null);
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]));

    postWebTurn()->assertAccepted();

    $thread = ThreadModel::query()->sole();
    $conversation = DB::table('agent_conversations')->sole();

    expect($thread->channel)->toBe('session:'.session(WebDriver::SESSION_KEY))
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

    session()->forget(WebDriver::SESSION_KEY);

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
