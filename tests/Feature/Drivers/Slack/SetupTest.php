<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\MessageHandler;

beforeEach(function (): void {
    $this->environment = sys_get_temp_dir().'/converse-env-'.Str::random(8);

    File::makeDirectory($this->environment);
    File::put($this->environment.'/.env', "APP_KEY=base64:key\n");

    $this->app->useEnvironmentPath($this->environment);

    config()->set('app.url', 'https://bots.example.com');
    config()->set('converse.connections.slack.bot_token');
    config()->set('converse.connections.slack.webhook_secret');

    Converse::bot('support-team', MessageHandler::class)->connection('slack');
});

afterEach(function (): void {
    File::deleteDirectory($this->environment);
});

/**
 * @param  array<string, mixed>  $responses
 */
function fakeSlack(array $responses = []): void
{
    Http::fake(fn (ClientRequest $request) => $responses[Str::after($request->url(), 'slack.com/api/')] ?? match (Str::after($request->url(), 'slack.com/api/')) {
        'auth.test' => $request->hasHeader('Authorization', 'Bearer xoxb-valid')
            ? Http::response(['ok' => true, 'user' => 'support', 'team' => 'Acme', 'bot_id' => 'B1'])
            : Http::response(['ok' => false, 'error' => 'invalid_auth']),
        'bots.info' => Http::response(['ok' => true, 'bot' => ['app_id' => 'A1']]),
        'apps.manifest.create' => Http::response(['ok' => true, 'app_id' => 'A1', 'credentials' => ['signing_secret' => str_repeat('a1', 16)]]),
        'apps.manifest.export' => Http::response(['ok' => true, 'manifest' => [
            'display_information' => ['name' => 'Custom'],
            'features' => ['slash_commands' => [['command' => '/support', 'url' => 'https://old.example.com']]],
            'settings' => ['event_subscriptions' => ['request_url' => 'https://old.example.com']],
        ]]),
        default => Http::response(['ok' => true]),
    });
}

/**
 * @return array<string, mixed>
 */
function sentManifest(string $method): array
{
    $request = Http::recorded(fn (ClientRequest $request): bool => str_ends_with($request->url(), $method))->first()[0];

    expect($request->header('Authorization'))->toBe(['Bearer xoxe.xoxp-config']);

    return json_decode((string) $request['manifest'], true);
}

it('creates a slack app and lets slack verify the application', function (): void {
    fakeSlack();

    $this->artisan('converse:setup', ['connection' => 'slack'])
        ->expectsOutputToContain('Your App Configuration Tokens')
        ->expectsQuestion('App configuration token', 'xoxe.xoxp-config')
        ->expectsOutputToContain('A1/install-on-team')
        ->expectsQuestion('Bot token', 'xoxb-valid')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsOutputToContain('@support is live in Acme.')
        ->assertSuccessful();

    expect(sentManifest('apps.manifest.create'))
        ->not->toHaveKey('settings')
        ->and(sentManifest('apps.manifest.create')['display_information']['name'])->toBe('Support Team')
        ->and(sentManifest('apps.manifest.create')['features']['bot_user']['display_name'])->toBe('support-team')
        ->and(sentManifest('apps.manifest.update')['settings'])->toMatchArray([
            'event_subscriptions' => ['bot_events' => ['app_mention', 'message.channels', 'message.groups', 'message.im', 'message.mpim', 'reaction_added', 'reaction_removed'], 'request_url' => 'https://bots.example.com/converse/support-team/slack'],
            'interactivity' => ['is_enabled' => true, 'request_url' => 'https://bots.example.com/converse/support-team/slack'],
        ])
        ->and(sentManifest('apps.manifest.update'))->not->toHaveKey('features.slash_commands')
        ->and(File::get($this->environment.'/.env'))
        ->toContain('SLACK_BOT_TOKEN="xoxb-valid"')
        ->toContain('SLACK_WEBHOOK_SECRET='.str_repeat('a1', 16));

    Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), 'apps.manifest.update') && $request['app_id'] === 'A1');
});

it('refuses a configuration token that is not one', function (): void {
    fakeSlack();

    $this->artisan('converse:setup', ['connection' => 'slack'])
        ->expectsQuestion('App configuration token', 'xoxe-1-refresh')
        ->expectsOutputToContain('Paste the access token starting with [xoxe.], not the refresh token.')
        ->assertFailed();

    Http::assertNothingSent();
});

it('refuses a bot token slack does not accept', function (string $token, string $error): void {
    fakeSlack();

    $this->artisan('converse:setup', ['connection' => 'slack'])
        ->expectsQuestion('App configuration token', 'xoxe.xoxp-config')
        ->expectsQuestion('Bot token', $token)
        ->expectsOutputToContain($error)
        ->assertFailed();

    Http::assertNotSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), 'apps.manifest.update'));
})->with([
    'user token' => ['xoxp-user', 'A bot token starts with [xoxb-].'],
    'revoked' => ['xoxb-revoked', 'Slack rejected this token.'],
]);

it('points the existing slack app at the new url and restores its event subscriptions', function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-valid');
    config()->set('converse.connections.slack.webhook_secret', 'existing-secret');

    fakeSlack();

    $this->artisan('converse:setup', ['connection' => 'slack'])
        ->expectsConfirmation('Keep using @support in Acme?', 'yes')
        ->expectsQuestion('App configuration token', 'xoxe.xoxp-config')
        ->expectsQuestion('What is the public URL of your application?', 'https://tunnel.example.com')
        ->doesntExpectOutputToContain('Saved')
        ->assertSuccessful();

    expect(sentManifest('apps.manifest.update'))->toBe([
        'display_information' => ['name' => 'Custom'],
        'features' => ['slash_commands' => [['command' => '/support', 'url' => 'https://tunnel.example.com/converse/support-team/slack']]],
        'settings' => [
            'event_subscriptions' => [
                'request_url' => 'https://tunnel.example.com/converse/support-team/slack',
                'bot_events' => ['app_mention', 'message.channels', 'message.groups', 'message.im', 'message.mpim', 'reaction_added', 'reaction_removed'],
            ],
            'interactivity' => ['is_enabled' => true, 'request_url' => 'https://tunnel.example.com/converse/support-team/slack'],
        ],
    ]);

    Http::assertNotSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), 'apps.manifest.create'));
});

it('asks for the signing secret of an existing app when none is configured', function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-valid');

    fakeSlack();

    $this->artisan('converse:setup', ['connection' => 'slack'])
        ->expectsConfirmation('Keep using @support in Acme?', 'yes')
        ->expectsQuestion('App configuration token', 'xoxe.xoxp-config')
        ->expectsOutputToContain('A1/general')
        ->expectsQuestion('Signing secret', str_repeat('b2', 16))
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->assertSuccessful();

    expect(File::get($this->environment.'/.env'))->toContain('SLACK_WEBHOOK_SECRET='.str_repeat('b2', 16));
});

it('creates a new app when the configured token stopped working', function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-revoked');

    fakeSlack();

    $this->artisan('converse:setup', ['connection' => 'slack'])
        ->expectsQuestion('App configuration token', 'xoxe.xoxp-config')
        ->expectsQuestion('Bot token', 'xoxb-valid')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->assertSuccessful();

    Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), 'apps.manifest.create'));
});

it('reports why slack could not verify the application', function (): void {
    fakeSlack(['apps.manifest.update' => Http::response(['ok' => false, 'error' => 'invalid_manifest', 'errors' => [
        ['message' => "Your URL didn't respond with the value of the challenge parameter.", 'pointer' => '/settings/event_subscriptions/request_url'],
    ]])]);

    $this->artisan('converse:setup', ['connection' => 'slack'])
        ->expectsQuestion('App configuration token', 'xoxe.xoxp-config')
        ->expectsQuestion('Bot token', 'xoxb-valid')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsOutputToContain("Slack API call [apps.manifest.update] failed with error [invalid_manifest]. Your URL didn't respond with the value of the challenge parameter.")
        ->assertFailed();
});
