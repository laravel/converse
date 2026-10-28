<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Facades\Converse;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    config()->set('converse.connections.slack.webhook_secret', 'secret');

    $this->driver = Converse::connection('slack');
});

it('normalizes an app_mention into a mention message threaded on the mention', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('slack/app_mention')));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->isMention())->toBeTrue()
        ->and($event->thread()->channel()->id())->toBe('C123')
        ->and($event->thread()->id())->toBe('1700000000.000100')
        ->and($event->id())->toBe('1700000000.000100')
        ->and($event->eventId())->toBe('Ev0001')
        ->and($event->sentAt()->getTimestamp())->toBe(1700000000);
});

it('distinguishes the current Slack bot from other bots', function (): void {
    Http::fake(['slack.com/api/auth.test' => Http::response(['ok' => true, 'bot_id' => 'BSELF'])]);
    $payload = payload('slack/channel_message');
    unset($payload['event']['user']);
    $payload['event']['subtype'] = 'bot_message';
    $payload['event']['bot_id'] = 'BOTHER';

    [$external] = iterator_to_array($this->driver->events($payload));

    $payload['event']['bot_id'] = 'BSELF';
    [$self] = iterator_to_array($this->driver->events($payload));

    expect($external->user()->isBot())->toBeTrue()
        ->and($external->user()->isSelf())->toBeFalse()
        ->and($self->user()->isSelf())->toBeTrue();

    Http::assertSentCount(1);
});

it('normalizes an im message into a direct message', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('slack/direct_message')));

    expect($event->isDirectMessage())->toBeTrue()
        ->and($event->isMention())->toBeFalse();
});

it('normalizes channel message mentions when app_mention is not subscribed', function (): void {
    $payload = payload('slack/channel_message');

    $payload['event']['text'] = '<@UBOT> deploy api';

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->isMention())->toBeTrue();
});

it('normalizes plain channel messages for subscribed and pattern routing', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('slack/channel_message')));

    expect($event->text())->toBe('deploy api to production')
        ->and($event->isMention())->toBeFalse()
        ->and($event->thread()->id())->toBe('1700000000.000100');
});

it('normalizes block_actions interactivity payloads into actions', function (): void {
    $payload = ['payload' => (string) json_encode(payload('slack/block_actions'))];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId())->toBe('approve-refund')
        ->and($event->value())->toBe('1042')
        ->and($event->messageId())->toBe('1700000000.000400')
        ->and($event->eventId())->toBe('1700000001.000000')
        ->and($event->user()->id())->toBe('U123')
        ->and($event->isDirectMessage())->toBeFalse()
        ->and($event->raw()['type'])->toBe('block_actions');
});

it('ignores link button clicks', function (): void {
    $fixture = payload('slack/block_actions');
    $fixture['actions'][] = ['type' => 'button', 'action_id' => 'link_0123456789abcdef01234567', 'action_ts' => '1700000002.000000'];

    $events = iterator_to_array($this->driver->events(['payload' => (string) json_encode($fixture)]));

    expect($events)->toHaveCount(1)
        ->and($events[0]->actionId())->toBe('approve-refund');
});

it('resolves interactivity from the container when the payload has no message', function (): void {
    $payload = ['payload' => (string) json_encode(payload('slack/block_actions_container'))];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId())->toBe('deploy-strategy')
        ->and($event->value())->toBe('canary')
        ->and($event->messageId())->toBe('1700000000.000600')
        ->and($event->thread()->channel()->id())->toBe('C777')
        ->and($event->thread()->id())->toBe('1700000000.000500')
        ->and($event->user()->username())->toBe('casey');
});

it('ignores Slack system message subtypes', function (): void {
    $subtypes = ['channel_join', 'channel_topic', 'group_leave', 'message_replied', 'tombstone'];

    foreach ($subtypes as $subtype) {
        $payload = payload('slack/channel_message');
        $payload['event']['subtype'] = $subtype;
        $payload['event']['text'] = '<@U123> has joined the channel';

        expect(iterator_to_array($this->driver->events($payload)))->toBeEmpty();
    }
});

it('keeps content carrying message subtypes', function (): void {
    foreach (['file_share', 'thread_broadcast', 'me_message', 'bot_message'] as $subtype) {
        $payload = payload('slack/channel_message');
        $payload['event']['subtype'] = $subtype;

        expect(iterator_to_array($this->driver->events($payload)))->toHaveCount(1);
    }
});

it('normalizes the Chat SDK Slack message update fixture', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('slack/message_changed')));

    expect($event)->toBeInstanceOf(MessageUpdated::class)
        ->and($event->message()->text())->toBe('deploy web to production')
        ->and($event->message()->id())->toBe('1700000000.000300')
        ->and($event->message()->eventId())->toBe('Ev0004')
        ->and($event->message()->editedAt()?->getTimestamp())->toBe(1700000060)
        ->and($event->thread()->id())->toBe('1700000000.000100')
        ->and($event->eventId())->toBe('Ev0004');
});

it('normalizes the Chat SDK Slack message deletion fixture', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('slack/message_deleted')));

    expect($event)->toBeInstanceOf(MessageDeleted::class)
        ->and($event->messageId())->toBe('1700000000.000300')
        ->and($event->deletedAt()?->getTimestamp())->toBe(1700000070)
        ->and($event->thread()->id())->toBe('1700000000.000100')
        ->and($event->eventId())->toBe('Ev0005')
        ->and($event->isDirectMessage())->toBeFalse()
        ->and($event->raw()['subtype'])->toBe('message_deleted');
});

it('normalizes a tombstone message change into a deletion', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('slack/message_tombstone')));

    expect($event)->toBeInstanceOf(MessageDeleted::class)
        ->and($event->messageId())->toBe('1700000000.000300')
        ->and($event->deletedAt()?->getTimestamp())->toBe(1700000080)
        ->and($event->thread()->channel()->id())->toBe('C123')
        ->and($event->thread()->id())->toBe('1700000000.000100')
        ->and($event->eventId())->toBe('Ev0006')
        ->and($event->isDirectMessage())->toBeFalse()
        ->and($event->raw()['message']['subtype'])->toBe('tombstone');
});

it('reads the deleted author from the previous message when a tombstone carries one', function (): void {
    $payload = payload('slack/message_tombstone');
    $payload['event']['previous_message'] = [
        'type' => 'message',
        'user' => 'U123',
        'text' => 'hello there',
        'ts' => '1700000000.000300',
        'thread_ts' => '1700000000.000100',
    ];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(MessageDeleted::class)
        ->and($event->messageId())->toBe('1700000000.000300')
        ->and($event->user()->id())->toBe('U123')
        ->and($event->user()->isSelf())->toBeFalse();
});

it('marks a tombstone for the bot own message as self', function (): void {
    $payload = payload('slack/message_tombstone');
    $payload['event']['previous_message'] = ['user' => 'UBOT', 'ts' => '1700000000.000300'];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->user()->isSelf())->toBeTrue();
});

it('threads a tombstone on itself when it has no thread parent', function (): void {
    $payload = payload('slack/message_tombstone');
    unset($payload['event']['message']['thread_ts']);

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(MessageDeleted::class)
        ->and($event->thread()->id())->toBe('1700000000.000300');
});

it('treats a tombstone in a direct message as a direct message deletion', function (): void {
    $payload = payload('slack/message_tombstone');
    $payload['event']['channel_type'] = 'im';

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event)->toBeInstanceOf(MessageDeleted::class)
        ->and($event->isDirectMessage())->toBeTrue();
});

it('still normalizes an ordinary message change into an update', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('slack/message_changed')));

    expect($event)->toBeInstanceOf(MessageUpdated::class)
        ->and($event)->not->toBeInstanceOf(MessageDeleted::class)
        ->and($event->message()->text())->toBe('deploy web to production');
});

it('ignores malformed Slack message lifecycle events', function (string $fixture, array $forget): void {
    $payload = payload($fixture);

    foreach ($forget as $key) {
        data_forget($payload, $key);
    }

    expect(iterator_to_array($this->driver->events($payload)))->toBeEmpty();
})->with([
    'updated message without content' => ['slack/message_changed', ['event.message']],
    'updated message without identity' => ['slack/message_changed', ['event.message.ts']],
    'deleted message without identity' => ['slack/message_deleted', ['event.deleted_ts', 'event.previous_message.ts']],
    'lifecycle event without channel' => ['slack/message_deleted', ['event.channel']],
    'tombstone without identity' => ['slack/message_tombstone', ['event.message.ts']],
    'tombstone without content' => ['slack/message_tombstone', ['event.message']],
    'tombstone without channel' => ['slack/message_tombstone', ['event.channel']],
]);

it('normalizes slash commands', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('slack/slash_command')));

    expect($event)->toBeInstanceOf(Command::class)
        ->and($event->name())->toBe('status')
        ->and($event->text())->toBe('production')
        ->and($event->eventId())->toBe('13345224609.738474920.8088930838d88f008e1')
        ->and($event->isDirectMessage())->toBeFalse()
        ->and($event->raw()['response_url'])->toBe('https://hooks.slack.com/commands/T123/1234/abcd');
});

it('normalizes reactions', function (): void {
    [$event] = iterator_to_array($this->driver->events([
        'type' => 'event_callback',
        'event' => [
            'type' => 'reaction_added',
            'user' => 'U123',
            'reaction' => 'thumbsup',
            'item' => ['channel' => 'C123', 'ts' => '1700000000.000100'],
            'event_ts' => '1700000001.000000',
        ],
    ]));

    expect($event)->toBeInstanceOf(Reaction::class)
        ->and($event->emoji())->toBe('thumbsup')
        ->and($event->messageId())->toBe('1700000000.000100')
        ->and($event->thread()->channel()->id())->toBe('C123')
        ->and($event->thread()->id())->toBe('1700000000.000100')
        ->and($event->isAdded())->toBeTrue()
        ->and($event->isDirectMessage())->toBeFalse()
        ->and($event->raw()['event_ts'])->toBe('1700000001.000000');
});

it('marks a reaction added by the current bot as self', function (): void {
    [$event] = iterator_to_array($this->driver->events([
        'type' => 'event_callback',
        'authorizations' => [['user_id' => 'USELF']],
        'event' => [
            'type' => 'reaction_added',
            'user' => 'USELF',
            'reaction' => 'eyes',
            'item' => ['channel' => 'C123', 'ts' => '1700000000.000100'],
            'event_ts' => '1700000001.000000',
        ],
    ]));

    expect($event->user()->isSelf())->toBeTrue();
});

it('does not mark a reaction added by another member as self', function (): void {
    [$event] = iterator_to_array($this->driver->events([
        'type' => 'event_callback',
        'authorizations' => [['user_id' => 'USELF']],
        'event' => [
            'type' => 'reaction_removed',
            'user' => 'U123',
            'reaction' => 'eyes',
            'item' => ['channel' => 'C123', 'ts' => '1700000000.000100'],
            'event_ts' => '1700000001.000000',
        ],
    ]));

    expect($event->user()->isSelf())->toBeFalse();
});

it('leaves a reaction at the channel root when the item carries no timestamp', function (): void {
    [$event] = iterator_to_array($this->driver->events([
        'type' => 'event_callback',
        'event' => [
            'type' => 'reaction_added',
            'user' => 'U123',
            'reaction' => 'thumbsup',
            'item' => ['channel' => 'C123'],
            'event_ts' => '1700000001.000000',
        ],
    ]));

    expect($event->thread()->id())->toBeNull()
        ->and($event->messageId())->toBeNull();
});

it('normalizes removed reactions', function (): void {
    [$event] = iterator_to_array($this->driver->events([
        'type' => 'event_callback',
        'event' => [
            'type' => 'reaction_removed',
            'user' => 'U123',
            'reaction' => 'thumbsup',
            'item' => ['channel' => 'C123', 'ts' => '1700000000.000100'],
            'event_ts' => '1700000001.000000',
        ],
    ]));

    expect($event)->toBeInstanceOf(Reaction::class)
        ->and($event->emoji())->toBe('thumbsup')
        ->and($event->isAdded())->toBeFalse();
});

it('ignores a Slack event type it does not normalize', function (): void {
    $payload = payload('slack/channel_message');
    $payload['event'] = ['type' => 'team_join', 'user' => ['id' => 'U999']];

    expect(iterator_to_array($this->driver->events($payload)))->toBeEmpty();
});

it('recognizes its own app without asking Slack who it is', function (): void {
    Http::fake();

    $payload = payload('slack/channel_message');
    $payload['api_app_id'] = 'A123';
    $payload['authorizations'] = [];
    unset($payload['event']['user']);
    $payload['event']['subtype'] = 'bot_message';
    $payload['event']['bot_id'] = 'BOTHER';
    $payload['event']['bot_profile'] = ['app_id' => 'A123'];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->user()->isSelf())->toBeTrue()
        ->and($event->user()->isBot())->toBeTrue();

    Http::assertNothingSent();
});

it('reports a failed identity lookup instead of claiming the message', function (): void {
    Exceptions::fake();
    Http::fake(['slack.com/api/auth.test' => Http::response(['ok' => false, 'error' => 'invalid_auth'])]);

    $payload = payload('slack/channel_message');
    $payload['authorizations'] = [];
    unset($payload['event']['user']);
    $payload['event']['subtype'] = 'bot_message';
    $payload['event']['bot_id'] = 'BOTHER';

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->user()->isSelf())->toBeFalse();

    Exceptions::assertReported(DriverRequestException::class);
});

it('leaves the event id null when a reaction carries no event timestamp', function (): void {
    [$event] = iterator_to_array($this->driver->events([
        'type' => 'event_callback',
        'event' => [
            'type' => 'reaction_added',
            'user' => 'U123',
            'reaction' => 'thumbsup',
            'item' => ['channel' => 'C123', 'ts' => '1700000000.000100'],
        ],
    ]));

    expect($event->eventId())->toBeNull();
});
