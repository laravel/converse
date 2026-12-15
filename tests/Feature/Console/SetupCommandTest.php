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
});

afterEach(function (): void {
    File::deleteDirectory($this->environment);
});

it('refuses a connection that cannot be set up from the terminal', function (): void {
    Http::fake();

    Converse::bot('support', MessageHandler::class)->connection('web');

    $this->artisan('converse:setup', ['connection' => 'web'])
        ->expectsOutputToContain('The [web] connection does not support terminal setup. Choose one of [slack, telegram, github, teams, whatsapp].')
        ->assertFailed();

    Http::assertNothingSent();
});

it('refuses a connection that is not registered on any bot', function (): void {
    Converse::bot('support', MessageHandler::class)->connection('slack');

    $this->artisan('converse:setup', ['connection' => 'telegram'])
        ->expectsOutputToContain("No bot uses the [telegram] connection. Add ->connection('telegram') to a bot in [routes/bot.php].")
        ->assertFailed();
});

it('refuses a bot that is not registered on the connection', function (): void {
    Converse::bot('support', MessageHandler::class)->connection('telegram');
    Converse::bot('sales', MessageHandler::class)->connection('slack');

    $this->artisan('converse:setup', ['connection' => 'telegram', '--bot' => 'sales'])
        ->expectsOutputToContain('The [sales] bot does not use the [telegram] connection.')
        ->assertFailed();
});

it('asks which connection and bot to set up', function (): void {
    config()->set('converse.connections.telegram.bot_token', '123:valid');
    config()->set('converse.connections.telegram-sales', ['driver' => 'telegram']);

    Converse::bot('support', MessageHandler::class)->connection('telegram');
    Converse::bot('sales', MessageHandler::class)->connection('telegram');

    Http::fake([
        'api.telegram.org/*/getMe' => Http::response(['ok' => true, 'result' => ['username' => 'sales_bot']]),
        'api.telegram.org/*/getUpdates' => Http::response(['ok' => true, 'result' => []]),
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
    ]);

    $this->artisan('converse:setup')
        ->expectsChoice('Which connection would you like to set up?', 'telegram', ['slack', 'telegram', 'github', 'teams', 'whatsapp', 'telegram-sales', 'Slack', 'Telegram', 'GitHub', 'Microsoft Teams', 'WhatsApp', 'Telegram (telegram-sales)'])
        ->expectsChoice('Which bot should answer on this connection?', 'sales', ['support', 'sales'])
        ->expectsOutputToContain('Connecting sales bot to Telegram')
        ->expectsConfirmation('Continue setup with @sales_bot?', 'yes')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->assertSuccessful();

    Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/setWebhook')
        && $request['url'] === 'https://bots.example.com/converse/sales/telegram');
});

it('refuses to run in production without being forced', function (): void {
    Http::fake();

    Converse::bot('support', MessageHandler::class)->connection('telegram');

    $this->app['env'] = 'production';

    $this->artisan('converse:setup', ['connection' => 'telegram'])
        ->expectsConfirmation('Are you sure you want to run this command?', 'no')
        ->assertFailed();

    Http::assertNothingSent();
});

it('refuses to run when no connection can be set up', function (): void {
    config()->set('converse.connections', ['web' => ['driver' => 'web']]);

    $this->artisan('converse:setup')
        ->expectsOutputToContain('None of your connections support terminal setup.')
        ->assertFailed();
});

it('warns that a cached configuration keeps the old credentials', function (): void {
    $this->app->instance('config_loaded_from_cache', true);

    Converse::bot('support', MessageHandler::class)->connection('telegram');

    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Unauthorized'], 401)]);

    $this->artisan('converse:setup', ['connection' => 'telegram'])
        ->expectsOutputToContain('Your configuration is cached.')
        ->expectsQuestion('What is your bot token?', 'not-a-token')
        ->assertFailed();
});
