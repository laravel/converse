<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Drivers\Slack\SlackDriver;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Http::fake(['slack.com/api/*' => Http::response(['ok' => true, 'ts' => '1700.1'])]);
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    config()->set('converse.connections.slack.webhook_secret', 'secret');

    $this->driver = Converse::connection('slack');
});

afterEach(function (): void {
    SlackDriver::resolveTokensUsing(null);
});

function sentWithToken(string $token): bool
{
    return Http::recorded()->contains(fn (array $pair): bool => $pair[0]->hasHeader('Authorization', "Bearer {$token}"));
}

it('keeps the configured token without a resolver', function (): void {
    iterator_to_array($this->driver->events(payload('slack/app_mention')));

    $this->driver->sendMessage(new Thread('slack', 'C123'), 'Hello');

    expect(sentWithToken('xoxb-test'))->toBeTrue();
});

it('resolves the token of the workspace an event came from', function (): void {
    SlackDriver::resolveTokensUsing(fn (string $team, string $connection): string => "xoxb-{$connection}-{$team}");

    iterator_to_array($this->driver->events(payload('slack/app_mention')));

    $this->driver->sendMessage(new Thread('slack', 'C123'), 'Hello');

    expect(sentWithToken('xoxb-slack-T123'))->toBeTrue();
});

it('prefers the workspace of the authorization in shared channels', function (): void {
    SlackDriver::resolveTokensUsing(fn (string $team): string => "xoxb-{$team}");
    $payload = payload('slack/channel_message');
    $payload['authorizations'][0]['team_id'] = 'T456';

    iterator_to_array($this->driver->events($payload));

    $this->driver->sendMessage(new Thread('slack', 'C123'), 'Hello');

    expect(sentWithToken('xoxb-T456'))->toBeTrue();
});

it('reads the workspace of interactions and commands', function (string $fixture): void {
    SlackDriver::resolveTokensUsing(fn (string $team): string => "xoxb-{$team}");
    $payload = payload($fixture);

    iterator_to_array($this->driver->events(['payload' => json_encode([...$payload, 'team' => ['id' => 'T789']])]));

    $this->driver->sendMessage(new Thread('slack', 'C123'), 'Hello');

    expect(sentWithToken('xoxb-T789'))->toBeTrue();
})->with(['slack/block_actions', 'slack/block_actions_container']);

it('reads the workspace of slash commands', function (): void {
    SlackDriver::resolveTokensUsing(fn (string $team): string => "xoxb-{$team}");

    iterator_to_array($this->driver->events([...payload('slack/slash_command'), 'team_id' => 'T789']));

    $this->driver->sendMessage(new Thread('slack', 'C123'), 'Hello');

    expect(sentWithToken('xoxb-T789'))->toBeTrue();
});

it('remembers the workspace of a channel for later turns', function (): void {
    SlackDriver::resolveTokensUsing(fn (string $team): string => "xoxb-{$team}");
    $payload = payload('slack/app_mention');
    $payload['team_id'] = 'T456';
    $payload['event']['channel'] = 'C456';

    iterator_to_array($this->driver->events(payload('slack/app_mention')));
    iterator_to_array($this->driver->events($payload));

    $driver = new SlackDriver(['name' => 'slack', 'driver' => 'slack', 'bot_token' => 'xoxb-test']);

    app(ThreadContext::class)->for(new Thread('slack', 'C123'), fn (): SentMessage => $driver->sendMessage(new Thread('slack', 'C123'), 'Hello'));

    expect(sentWithToken('xoxb-T123'))->toBeTrue()
        ->and(sentWithToken('xoxb-T456'))->toBeFalse();
});

it('falls back to the configured token when the workspace is unknown', function (): void {
    $resolved = [];
    SlackDriver::resolveTokensUsing(function (string $team) use (&$resolved): ?string {
        $resolved[] = $team;

        return null;
    });

    $this->driver->sendMessage(new Thread('slack', 'C123'), 'Hello');

    iterator_to_array($this->driver->events(payload('slack/app_mention')));

    app(ThreadContext::class)->for(new Thread('slack', 'C999'), fn () => $this->driver->sendMessage(new Thread('slack', 'C999'), 'Hello'));

    expect($resolved)->toBe(['T123'])
        ->and(Http::recorded()->every(fn (array $pair): bool => $pair[0]->hasHeader('Authorization', 'Bearer xoxb-test')))->toBeTrue();
});
