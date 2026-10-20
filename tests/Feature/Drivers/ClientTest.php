<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Exceptions\UnsupportedCapabilityException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;

it('sends authenticated requests to the Slack API', function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'view' => ['id' => 'V1']])]);

    $response = (new Thread('slack', 'C123', '9'))->client()->post('views.open', ['trigger_id' => 'T1']);

    expect($response->json('view.id'))->toBe('V1');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://slack.com/api/views.open'
        && $request->hasHeader('Authorization', 'Bearer xoxb-test')
        && $request['trigger_id'] === 'T1');
});

it('throws when Slack answers ok false', function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    Http::fake(['slack.com/*' => Http::response(['ok' => false, 'error' => 'invalid_trigger'])]);

    (new Thread('slack', 'C123', '9'))->client()->post('views.open');
})->throws(DriverException::class, 'Slack API call failed with error [invalid_trigger].');

it('sends requests through the Telegram bot endpoint', function (): void {
    config()->set('converse.connections.telegram.bot_token', '123:abc');
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);

    (new Thread('telegram', '55', null))->client()->post('sendDice', ['chat_id' => 55]);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.telegram.org/bot123:abc/sendDice'
        && $request['chat_id'] === 55);
});

it('sends requests to GitHub with an installation token for the thread repository', function (): void {
    githubFake(['api.github.com/repos/laravel/converse/labels' => Http::response([['name' => 'bug']])]);
    bindConnection(githubApp(), 'github');

    $labels = (new Thread('github', 'laravel/converse', '42'))->client()->get('repos/laravel/converse/labels');

    expect($labels->json('0.name'))->toBe('bug');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.github.com/repos/laravel/converse/labels'
        && $request->hasHeader('Authorization', 'Bearer ghs_test')
        && $request->hasHeader('Accept', 'application/vnd.github+json'));
});

it('creates a client without a thread', function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    githubFake(['api.github.com/user/repos' => Http::response([])]);
    bindConnection(githubApp(), 'github');
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);

    Converse::client('slack')->post('auth.test');
    Converse::client('github')->get('user/repos');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://slack.com/api/auth.test');
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.github.com/user/repos'
        && $request->hasHeader('Authorization', 'Bearer ghs_test'));
});

it('throws when the connection has no client', function (): void {
    $thread = new Thread('terminal', 'terminal', null);

    $thread->client();
})->throws(UnsupportedCapabilityException::class);

it('throws when the fake connection has no client', function (): void {
    Converse::fake();

    Converse::client('slack');
})->throws(UnsupportedCapabilityException::class, 'The [fake] connection does not provide a platform API client.');
