<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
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
use Laravel\Converse\Tests\Fixtures\MessageHandler;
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
 * @return array<int, array{event: string, data: array<string, mixed>}>
 */
function webFrames(string $body): array
{
    return collect(explode("\n\n", trim($body)))
        ->filter(fn (string $frame): bool => $frame !== '')
        ->map(fn (string $frame): array => [
            'event' => str($frame)->after('event: ')->before("\n")->value(),
            'data' => json_decode(str($frame)->after('data: ')->value(), true, flags: JSON_THROW_ON_ERROR),
        ])
        ->values()
        ->all();
}

/**
 * @param  array<string, mixed>  $payload
 * @return array<int, array{event: string, data: array<string, mixed>}>
 */
function webSend(array $payload = ['conversation' => 'c1', 'text' => 'hello'], string $bot = 'support'): array
{
    return webFrames(test()->actingAs(webUser())->post("/converse/{$bot}/web", $payload)->streamedContent());
}

beforeEach(function (): void {
    MessageHandler::$callback = null;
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

it('turns a posted button press into an action', function (): void {
    [$event] = iterator_to_array(webDriver()->events([
        'user' => 'u1',
        'conversation' => 'c1',
        'action' => ['id' => 'approve', 'value' => 'token'],
    ]));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId())->toBe('approve')
        ->and($event->value())->toBe('token');
});

it('streams a handler reply and closes the turn', function (): void {
    MessageHandler::$callback = fn (Message $message): mixed => $message->thread()->send('Hi there');

    Converse::bot('support', MessageHandler::class)->connection('web');

    $frames = webSend();

    expect($frames)->toHaveCount(2)
        ->and($frames[0]['event'])->toBe('message')
        ->and($frames[0]['data']['text'])->toBe('Hi there')
        ->and($frames[1])->toBe(['event' => 'done', 'data' => ['status' => 'completed']]);
});

it('streams generated deltas before the finished message', function (): void {
    Converse::agent('support', SupportAgent::class)->connection('web');

    $frames = collect(webSend());

    expect($frames->where('event', 'delta'))->not->toBeEmpty()
        ->and($frames->where('event', 'delta')->pluck('data.text')->implode(''))->toBe('Hello!')
        ->and($frames->last())->toBe(['event' => 'done', 'data' => ['status' => 'completed']]);
});

it('streams a status label while a turn is working', function (): void {
    MessageHandler::$callback = function (Message $message): void {
        $message->thread()->typing('Looking that up...');
        $message->thread()->send('Done');
    };

    Converse::bot('support', MessageHandler::class)->connection('web');

    expect(collect(webSend())->firstWhere('event', 'status'))
        ->toBe(['event' => 'status', 'data' => ['label' => 'Looking that up...']]);
});

it('streams a card as text with its actions', function (): void {
    MessageHandler::$callback = fn (Message $message): mixed => $message->thread()->send(
        Card::make('Deploy?')->withChildren(
            Text::make('This ships to production.'),
            Actions::make(Button::make('yes')->withLabel('Ship it')->withValue('go')->primary()),
        ),
    );

    Converse::bot('support', MessageHandler::class)->connection('web');

    $card = collect(webSend())->firstWhere('event', 'message');

    expect($card['data']['title'])->toBe('Deploy?')
        ->and($card['data']['text'])->toBe('Deploy?')
        ->and($card['data']['actions'])->toHaveCount(1)
        ->and($card['data']['actions'][0]['id'])->toBe('yes')
        ->and($card['data']['actions'][0]['label'])->toBe('Ship it')
        ->and($card['data']['actions'][0]['style'])->toBe('primary');
});

it('reports a failed turn instead of an empty stream', function (): void {
    MessageHandler::$callback = function (): void {
        throw new RuntimeException('Nope');
    };

    Converse::bot('support', MessageHandler::class)->connection('web');

    $frames = webSend();

    expect($frames[0]['event'])->toBe('error')
        ->and($frames[0]['data']['message'])->toBe('Something went wrong while handling that message.')
        ->and($frames[1])->toBe(['event' => 'done', 'data' => ['status' => 'failed']]);
});

it('names the reason a turn failed while debugging', function (): void {
    config()->set('app.debug', true);

    MessageHandler::$callback = function (): void {
        throw new RuntimeException('Nope');
    };

    Converse::bot('support', MessageHandler::class)->connection('web');

    expect(webSend()[0]['data']['message'])->toBe('Nope');
});

it('reports a message that joined a turn already running', function (): void {
    Converse::agent('support', SupportAgent::class)->connection('web');

    app(ThreadCoordinator::class)->markScheduled('support', new Thread('web', 'u1:c1'), 0);

    expect(webSend())->toBe([['event' => 'done', 'data' => ['status' => 'steered']]]);
});

it('leaves the webhook route to the platform connections', function (): void {
    Converse::bot('support', MessageHandler::class)->connection('web');

    test()->post('/converse/support/telegram')->assertNotFound();
});

it('keeps the transcript for a browser thread', function (): void {
    MessageHandler::$callback = fn (Message $message): mixed => $message->thread()->send('Hi there');

    Converse::bot('support', MessageHandler::class)->connection('web');

    webSend();

    $messages = app(ConversationStore::class)
        ->messages(new Thread('web', 'u1:c1'), 'support')
        ->map(fn (Message $message): string => $message->text());

    expect($messages->all())->toBe(['Hi there', 'hello']);
});

it('keeps answering when the browser posts an empty message id', function (): void {
    MessageHandler::$callback = fn (Message $message): mixed => $message->thread()->send('Hi there');

    Converse::bot('support', MessageHandler::class)->connection('web');

    webSend(['conversation' => 'c1', 'text' => 'one', 'id' => '']);

    expect(collect(webSend(['conversation' => 'c1', 'text' => 'two', 'id' => '']))->last())
        ->toBe(['event' => 'done', 'data' => ['status' => 'completed']]);
});

it('writes nothing when no browser is listening to the thread', function (): void {
    MessageHandler::$callback = fn (Message $message): mixed => $message->thread()->send('Hi there');

    Converse::bot('support', MessageHandler::class)->connection('web');

    ob_start();

    new Thread('web', 'u2:c2', null, null, true, 'support')->send('Nobody is here');

    expect(ob_get_clean())->toBe('');
});

it('refuses a bot that is not bound to the web connection', function (): void {
    Converse::bot('support', MessageHandler::class)->connection('telegram');

    test()->actingAs(webUser())->post('/converse/support/web', ['conversation' => 'c1', 'text' => 'hi'])
        ->assertNotFound();
});

it('refuses an unknown bot', function (): void {
    test()->actingAs(webUser())->post('/converse/missing/web', ['conversation' => 'c1', 'text' => 'hi'])
        ->assertNotFound();
});

it('refuses a request without a conversation', function (): void {
    Converse::bot('support', MessageHandler::class)->connection('web');

    test()->actingAs(webUser())->postJson('/converse/support/web', ['text' => 'hi'])
        ->assertStatus(422);
});

it('finishes a generated answer with the stored message', function (): void {
    Converse::agent('support', SupportAgent::class)->connection('web');

    expect(collect(webSend())->firstWhere('event', 'message'))
        ->data->text->toBe('Hello!');
});

it('keeps a button value the browser can post back', function (): void {
    MessageHandler::$callback = fn (Message $message): mixed => $message->thread()->send(
        Card::make('Deploy?')->withChildren(Actions::make(Button::make('yes')->withValue('go'))),
    );

    Converse::bot('support', MessageHandler::class)->connection('web');

    expect(collect(webSend())->firstWhere('event', 'message')['data']['actions'][0]['value'])->toBe('go');
});
