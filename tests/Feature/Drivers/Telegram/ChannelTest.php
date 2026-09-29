<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Channel;
use Laravel\Converse\Contracts\Drivers\SupportsListMessages;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    config()->set('converse.connections.telegram.bot_token', 'test-token');
    config()->set('converse.connections.telegram.bot_username', 'converse_bot');

    $this->driver = Converse::connection('telegram');
});

it('fetches chat information and counts members outside private chats', function (): void {
    Http::fake(['api.telegram.org/*' => Http::sequence()
        ->push(['ok' => true, 'result' => ['id' => -100, 'type' => 'supergroup', 'title' => 'Support']])
        ->push(['ok' => true, 'result' => 25])
        ->push(['ok' => true, 'result' => ['id' => 12345, 'type' => 'private', 'first_name' => 'Jane']]),
    ]);

    $group = $this->driver->getChannel(new Channel('-100', null, null, null, null));
    $private = $this->driver->getChannel(new Channel('12345', null, null, null, null));

    expect($group->id())->toBe('-100')
        ->and($group->name())->toBe('Support')
        ->and($group->isDirectMessage())->toBeFalse()
        ->and($group->memberCount())->toBe(25)
        ->and($private->name())->toBe('Jane')
        ->and($private->isDirectMessage())->toBeTrue()
        ->and($private->memberCount())->toBeNull();

    Http::assertSentCount(3);
});

it('finds a public chat by username', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['id' => -1001234567890, 'type' => 'channel']])]);

    expect($this->driver->findChannel('@laravelnews'))->toEqual(new Thread('telegram', '-1001234567890'));

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'getChat') && $request['chat_id'] === '@laravelnews');
});

it('returns nothing when Telegram cannot resolve the username', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'chat not found'], 400)]);

    expect($this->driver->findChannel('@nobody'))->toBeNull();
});

it('surfaces a chat lookup that failed for any other reason', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Unauthorized'], 401)]);

    $this->driver->findChannel('@laravelnews');
})->throws(DriverRequestException::class);

it('renders Telegram mentions from usernames and falls back to inline links', function (): void {
    expect($this->driver->mention(new User('1', username: 'jane'))->content())->toBe('@jane')
        ->and($this->driver->mention(new User('2', 'Jane [Doe]'))->content())->toBe('[Jane Doe](tg://user?id=2)')
        ->and($this->driver->mention('3')->content())->toBe('[3](tg://user?id=3)');
});

it('does not support reading message history', function (): void {
    expect($this->driver)->not->toBeInstanceOf(SupportsListMessages::class);

    $thread = new Thread('telegram', '12345');

    expect(iterator_to_array($thread->messages()))->toBeEmpty();
});
