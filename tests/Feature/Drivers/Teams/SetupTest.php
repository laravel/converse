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
    File::put($this->environment.'/.env', "APP_KEY=base64:key\nTEAMS_CLIENT_ID=\n");

    $this->app->useEnvironmentPath($this->environment);

    config()->set('app.url', 'https://bots.example.com');
    config()->set('converse.connections.teams', ['driver' => 'teams']);

    Converse::bot('support', MessageHandler::class)->connection('teams');

    Http::fake(['login.microsoftonline.com/*' => fn (ClientRequest $request) => $request['client_secret'] === 'valid-secret'
        ? Http::response(['access_token' => 'bot-token', 'expires_in' => 3600])
        : Http::response(['error' => 'invalid_client'], 401)]);
});

afterEach(function (): void {
    File::deleteDirectory($this->environment);
});

it('connects a bot after Microsoft Entra accepts its credentials', function (): void {
    $this->artisan('converse:setup', ['connection' => 'teams'])
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsOutputToContain('https://bots.example.com/converse/support/teams')
        ->expectsQuestion('What is your bot ID?', '11111111-2222-3333-4444-555555555555')
        ->expectsQuestion('What is the client secret?', 'valid-secret')
        ->expectsQuestion('What is your Microsoft Entra tenant ID?', '99999999-8888-7777-6666-555555555555')
        ->expectsOutputToContain('Your Teams bot is ready')
        ->assertSuccessful();

    expect(File::get($this->environment.'/.env'))
        ->toContain('TEAMS_CLIENT_ID="11111111-2222-3333-4444-555555555555"')
        ->toContain('TEAMS_CLIENT_SECRET="valid-secret"')
        ->toContain('TEAMS_TENANT_ID="99999999-8888-7777-6666-555555555555"');

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://login.microsoftonline.com/99999999-8888-7777-6666-555555555555/oauth2/v2.0/token');
});

it('asks again when Microsoft Entra rejects the credentials, and allows a multi-tenant bot', function (): void {
    $this->artisan('converse:setup', ['connection' => 'teams'])
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsQuestion('What is your bot ID?', '11111111-2222-3333-4444-555555555555')
        ->expectsQuestion('What is the client secret?', 'wrong-secret')
        ->expectsQuestion('What is your Microsoft Entra tenant ID?', '')
        ->expectsOutputToContain('Microsoft Entra rejected these credentials.')
        ->expectsQuestion('What is your bot ID?', '11111111-2222-3333-4444-555555555555')
        ->expectsQuestion('What is the client secret?', 'valid-secret')
        ->expectsQuestion('What is your Microsoft Entra tenant ID?', '')
        ->assertSuccessful();

    expect(File::get($this->environment.'/.env'))
        ->toContain('TEAMS_CLIENT_SECRET="valid-secret"')
        ->not->toContain('TEAMS_TENANT_ID');

    Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/botframework.com/oauth2/v2.0/token'));
});

it('refuses a bot ID that is not a GUID', function (): void {
    $this->artisan('converse:setup', ['connection' => 'teams'])
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsQuestion('What is your bot ID?', 'WJZ8Q~not-a-guid')
        ->expectsOutputToContain('A bot ID looks like [00000000-0000-0000-0000-000000000000].')
        ->assertFailed();

    Http::assertNothingSent();
});

it('keeps working credentials when asked to continue with the configured bot', function (): void {
    config()->set('converse.connections.teams.client_id', '11111111-2222-3333-4444-555555555555');
    config()->set('converse.connections.teams.client_secret', 'valid-secret');

    $this->artisan('converse:setup', ['connection' => 'teams'])
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsOutputToContain('11111111-2222-3333-4444-555555555555 is already configured.')
        ->expectsConfirmation('Continue setup with the bot [11111111-2222-3333-4444-555555555555]?', 'yes')
        ->expectsOutputToContain('Your Teams bot is ready')
        ->assertSuccessful();

    expect(File::get($this->environment.'/.env'))->not->toContain('TEAMS_CLIENT_SECRET');
});

it('refuses a tenant ID that is not a GUID', function (): void {
    $this->artisan('converse:setup', ['connection' => 'teams'])
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsQuestion('What is your bot ID?', '11111111-2222-3333-4444-555555555555')
        ->expectsQuestion('What is the client secret?', 'valid-secret')
        ->expectsQuestion('What is your Microsoft Entra tenant ID?', 'contoso')
        ->expectsOutputToContain('A tenant ID looks like [00000000-0000-0000-0000-000000000000].')
        ->assertFailed();
});
