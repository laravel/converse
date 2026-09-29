<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Channel;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    config()->set('converse.connections.slack.webhook_secret', 'secret');

    $this->driver = Converse::connection('slack');
});

it('fetches channel information including the platform payload', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'channel' => [
        'id' => 'C123',
        'name' => 'general',
        'is_im' => false,
        'num_members' => 42,
    ]])]);

    $info = $this->driver->getChannel(new Channel('C123', null, null, null, null));

    expect($info->id())->toBe('C123')
        ->and($info->name())->toBe('general')
        ->and($info->isDirectMessage())->toBeFalse()
        ->and($info->memberCount())->toBe(42)
        ->and($info->memberCount())->toBe(42);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'conversations.info')
        && $request->header('Content-Type')[0] === 'application/x-www-form-urlencoded'
        && $request['channel'] === 'C123'
        && $request['include_num_members'] === true);
});

it('looks the channel up once per thread', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'channel' => [
        'id' => 'C123',
        'name' => 'general',
        'num_members' => 42,
    ]])]);

    $thread = new Thread('slack', 'C123', '9');

    expect($thread->channel()->id())->toBe('C123')
        ->and($thread->channel()->name())->toBe('general')
        ->and($thread->channel()->memberCount())->toBe(42)
        ->and($thread->channel()->isDirectMessage())->toBeFalse();

    Http::assertSentCount(1);
});

it('finds a channel by name across every page of the conversation list', function (): void {
    Http::fake(['slack.com/*' => Http::sequence()
        ->push(['ok' => true, 'channels' => [['id' => 'C1', 'name' => 'random']], 'response_metadata' => ['next_cursor' => 'page-two']])
        ->push(['ok' => true, 'channels' => [['id' => 'C2', 'name' => 'incidents']], 'response_metadata' => ['next_cursor' => '']]),
    ]);

    expect($this->driver->findChannel('#incidents'))->toEqual(new Thread('slack', 'C2'));

    Http::assertSentCount(2);
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'conversations.list')
        && $request['types'] === 'public_channel,private_channel');
});

it('returns nothing when no channel carries the name', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'channels' => [['id' => 'C1', 'name' => 'random']]])]);

    expect($this->driver->findChannel('#incidents'))->toBeNull();
});

it('falls back to public channels when the private channel scope is missing', function (): void {
    Http::fake(['slack.com/*' => Http::sequence()
        ->push(['ok' => false, 'error' => 'missing_scope'])
        ->push(['ok' => true, 'channels' => [['id' => 'C2', 'name' => 'incidents']]]),
    ]);

    expect($this->driver->findChannel('#incidents'))->toEqual(new Thread('slack', 'C2'));

    Http::assertSentCount(2);
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'conversations.list')
        && $request['types'] === 'public_channel');
});

it('surfaces a channel lookup that failed for any other reason', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => false, 'error' => 'invalid_auth'])]);

    $this->driver->findChannel('#incidents');
})->throws(DriverException::class);

it('stops paginating when the conversation list repeats a cursor', function (): void {
    Http::fake(['slack.com/*' => Http::response([
        'ok' => true,
        'channels' => [['id' => 'C1', 'name' => 'random']],
        'response_metadata' => ['next_cursor' => 'stuck'],
    ])]);

    expect($this->driver->findChannel('#incidents'))->toBeNull();

    Http::assertSentCount(2);
});

it('finds a user by handle across every page of the user list', function (): void {
    Http::fake(['slack.com/*' => Http::sequence()
        ->push(['ok' => true, 'members' => [['id' => 'U1', 'name' => 'jane']], 'response_metadata' => ['next_cursor' => 'page-two']])
        ->push(['ok' => true, 'members' => [['id' => 'U2', 'name' => 'nuno', 'profile' => ['display_name' => 'Nuno Maduro']]], 'response_metadata' => ['next_cursor' => '']]),
    ]);

    expect($this->driver->findUser('@nuno'))->toEqual(new User('U2', 'Nuno Maduro', 'nuno'));

    Http::assertSentCount(2);
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'users.list'));
});

it('finds a user by display name and skips deleted accounts', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'members' => [
        ['id' => 'U1', 'name' => 'nuno', 'deleted' => true],
        ['id' => 'U2', 'name' => 'nmaduro', 'profile' => ['display_name' => 'nuno']],
    ]])]);

    expect($this->driver->findUser('@nuno'))->toEqual(new User('U2', 'nuno', 'nmaduro'));
});

it('returns nothing when no user carries the handle', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'members' => [['id' => 'U1', 'name' => 'jane']]])]);

    expect($this->driver->findUser('@nuno'))->toBeNull();
});

it('prefers the handle owner over anyone who copied it into a display name', function (): void {
    Http::fake(['slack.com/*' => Http::sequence()
        ->push(['ok' => true, 'members' => [['id' => 'U9', 'name' => 'imposter', 'profile' => ['display_name' => 'nuno']]], 'response_metadata' => ['next_cursor' => 'page-two']])
        ->push(['ok' => true, 'members' => [['id' => 'U2', 'name' => 'nuno']], 'response_metadata' => ['next_cursor' => '']]),
    ]);

    expect($this->driver->findUser('@nuno'))->toEqual(new User('U2', null, 'nuno'));
});

it('resolves nobody when more than one display name carries the name', function (): void {
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'members' => [
        ['id' => 'U1', 'name' => 'nmaduro', 'profile' => ['display_name' => 'nuno']],
        ['id' => 'U9', 'name' => 'imposter', 'profile' => ['display_name' => 'nuno']],
    ]])]);

    expect($this->driver->findUser('@nuno'))->toBeNull();
});

it('renders Slack user mentions', function (): void {
    expect($this->driver->mention('U123')->content())->toBe('<@U123>')
        ->and($this->driver->mention(new User('U456', 'Jane'))->content())->toBe('<@U456>');
});
