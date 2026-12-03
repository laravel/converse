<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;

beforeEach(function (): void {
    config()->set('converse.connections.teams.client_id', 'app-id');
    config()->set('converse.connections.teams.client_secret', 'secret');
    config()->set('converse.connections.teams.tenant_id', 'tenant-1');

    $this->driver = Converse::connection('teams');
});

it('normalizes a personal chat message into a direct message event', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('teams/personal_message')));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->text())->toBe('Hello there')
        ->and($event->isDirectMessage())->toBeTrue()
        ->and($event->isMention())->toBeFalse()
        ->and($event->user()->id())->toBe('00000000-0000-0000-0000-00000000000a')
        ->and($event->user()->name())->toBe('Jane Doe')
        ->and($event->user()->isBot())->toBeFalse()
        ->and($event->thread()->channel()->id())->toBe('a:1personal-conversation')
        ->and($event->thread()->id())->toBeNull()
        ->and($event->id())->toBe('1700000000001')
        ->and($event->eventId())->toBe('1700000000001')
        ->and($event->sentAt()->getTimestamp())->toBe(1700000000);
});

it('splits a channel reply chain into a channel and thread and strips the bot mention', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('teams/channel_mention')));

    expect($event)->toBeInstanceOf(Message::class)
        ->and($event->isMention())->toBeTrue()
        ->and($event->isDirectMessage())->toBeFalse()
        ->and($event->text())->toBe('what is "due" for @Sam?')
        ->and($event->thread()->channel()->id())->toBe('19:general@thread.tacv2')
        ->and($event->thread()->id())->toBe('1699999999999');
});

it('does not treat a mention of another user as a bot mention', function (): void {
    $payload = payload('teams/channel_mention');
    $payload['entities'] = [$payload['entities'][1]];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->isMention())->toBeFalse();
});

it('marks messages from the bot itself and from other bots', function (): void {
    $payload = payload('teams/personal_message');
    $payload['from'] = ['id' => '28:bot-app-id', 'name' => 'Converse'];

    [$self] = iterator_to_array($this->driver->events($payload));

    $payload['from'] = ['id' => '28:other-bot', 'name' => 'Other'];

    [$other] = iterator_to_array($this->driver->events($payload));

    expect($self->user()->isSelf())->toBeTrue()
        ->and($self->user()->isBot())->toBeTrue()
        ->and($other->user()->isSelf())->toBeFalse()
        ->and($other->user()->isBot())->toBeTrue();
});

it('normalizes an Adaptive Card submit into an action event', function (): void {
    [$event] = iterator_to_array($this->driver->events(payload('teams/card_action')));

    expect($event)->toBeInstanceOf(Action::class)
        ->and($event->actionId())->toBe('approve-refund')
        ->and($event->value())->toBe('1042')
        ->and($event->messageId())->toBe('1699999999000')
        ->and($event->isDirectMessage())->toBeTrue();
});

it('reads the chosen option of a submitted select', function (): void {
    $payload = payload('teams/card_action');
    $payload['value'] = ['converse_action' => 'pick', 'converse_select' => 'pick', 'pick' => 'blue'];

    [$event] = iterator_to_array($this->driver->events($payload));

    expect($event->actionId())->toBe('pick')
        ->and($event->value())->toBe('blue');
});

it('ignores activities that are not messages and messages without text', function (): void {
    $update = payload('teams/personal_message');
    $update['type'] = 'conversationUpdate';

    $empty = payload('teams/personal_message');
    $empty['text'] = '';

    $orphan = payload('teams/personal_message');
    unset($orphan['conversation']);

    expect(iterator_to_array($this->driver->events($update)))->toBeEmpty()
        ->and(iterator_to_array($this->driver->events($empty)))->toBeEmpty()
        ->and(iterator_to_array($this->driver->events($orphan)))->toBeEmpty();
});

it('replies on the service url the conversation last arrived from', function (): void {
    Http::fake([
        'login.microsoftonline.com/*' => Http::response(['access_token' => 'bot-token', 'expires_in' => 3600]),
        'smba.trafficmanager.net/*' => Http::response(['id' => 'reply-1']),
    ]);

    [$event] = iterator_to_array($this->driver->events(payload('teams/personal_message')));

    $this->driver->sendMessage($event->thread(), 'Hi');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://smba.trafficmanager.net/amer/v3/conversations/a%3A1personal-conversation/activities');
});
