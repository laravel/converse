<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Http\Controllers\WebhookController;
use Laravel\Converse\Tests\Fixtures\MessageHandler;

beforeEach(function (): void {
    $this->environment = sys_get_temp_dir().'/converse-env-'.Str::random(8);

    File::makeDirectory($this->environment);
    File::put($this->environment.'/.env', "APP_KEY=base64:key\nTELEGRAM_BOT_TOKEN=\n");

    $this->app->useEnvironmentPath($this->environment);

    config()->set('app.url', 'https://bots.example.com');

    Converse::bot('support', MessageHandler::class)->connection('telegram');
});

afterEach(function (): void {
    File::deleteDirectory($this->environment);
});

function fakeTelegram(): void
{
    $ok = fn (mixed $result): array => ['ok' => true, 'result' => $result];

    Http::fake([
        'api.telegram.org/bot123:valid/getMe' => Http::response($ok(['username' => 'support_bot'])),
        'api.telegram.org/bot*/getMe' => Http::response(['ok' => false, 'description' => 'Unauthorized'], 401),
        'api.telegram.org/*' => Http::response($ok(true)),
    ]);
}

function setupEnv(): string
{
    return File::get(test()->environment.'/.env');
}

it('connects a new bot and registers its webhook', function (): void {
    fakeTelegram();

    $this->artisan('converse:setup', ['connection' => 'telegram'])
        ->expectsOutputToContain('@BotFather')
        ->expectsQuestion('Bot token', '123:valid')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsOutputToContain('Send it a message to try it.')
        ->expectsOutputToContain('@support_bot is ready.')
        ->assertSuccessful();

    $secret = config()->string('converse.connections.telegram.webhook_secret');

    expect(setupEnv())
        ->toContain('TELEGRAM_BOT_TOKEN="123:valid"')
        ->toContain('TELEGRAM_BOT_USERNAME="support_bot"')
        ->toContain("TELEGRAM_WEBHOOK_SECRET={$secret}")
        ->and($secret)->toMatch('/^[A-Za-z0-9]{64}$/')
        ->and(config('converse.connections.telegram.bot_token'))->toBe('123:valid');

    Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/setWebhook')
        && $request['url'] === 'https://bots.example.com/converse/support/telegram'
        && $request['secret_token'] === $secret
        && $request['allowed_updates'] === ['message', 'edited_message', 'channel_post', 'edited_channel_post', 'callback_query', 'message_reaction']);
});

it('registers the webhook at the path of the webhook route', function (): void {
    Route::setRoutes(new RouteCollection);
    Route::post('/hooks/{bot}/{connection}', WebhookController::class)->name('converse.webhook');

    fakeTelegram();

    $this->artisan('converse:setup', ['connection' => 'telegram'])
        ->expectsQuestion('Bot token', '123:valid')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->assertSuccessful();

    Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/setWebhook')
        && $request['url'] === 'https://bots.example.com/hooks/support/telegram');
});

it('refuses a token Telegram does not accept', function (string $token, string $error): void {
    fakeTelegram();

    $this->artisan('converse:setup', ['connection' => 'telegram'])
        ->expectsQuestion('Bot token', $token)
        ->expectsOutputToContain($error)
        ->assertFailed();

    Http::assertNotSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/setWebhook'));
})->with([
    'malformed' => ['not-a-token', 'A bot token looks like [123456789:AAH...]'],
    'revoked' => ['123:revoked', 'Telegram rejected this token.'],
]);

it('refuses a url chat platforms cannot reach', function (string $url, string $error): void {
    fakeTelegram();

    $this->artisan('converse:setup', ['connection' => 'telegram'])
        ->expectsQuestion('Bot token', '123:valid')
        ->expectsQuestion('What is the public URL of your application?', $url)
        ->expectsOutputToContain($error)
        ->assertFailed();

    Http::assertNotSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/setWebhook'));
})->with([
    'plain http' => ['http://bots.example.com', 'The URL must start with [https://].'],
    'herd site' => ['https://converse.test', '[converse.test] is not reachable from the internet. Use a tunnel or deployed URL.'],
    'localhost' => ['https://localhost:8000', '[localhost] is not reachable from the internet.'],
    'private network' => ['https://192.168.1.20', '[192.168.1.20] is not reachable from the internet.'],
    'loopback' => ['https://127.0.0.1', '[127.0.0.1] is not reachable from the internet.'],
    'ipv6 loopback' => ['https://[::1]', '[::1] is not reachable from the internet.'],
    'mdns host' => ['https://converse.local', '[converse.local] is not reachable from the internet.'],
]);

it('builds the webhook url from the public url', function (): void {
    fakeTelegram();

    $this->artisan('converse:setup', ['connection' => 'telegram'])
        ->expectsQuestion('Bot token', '123:valid')
        ->expectsQuestion('What is the public URL of your application?', 'https://tunnel.example.com/')
        ->assertSuccessful();

    Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/setWebhook')
        && $request['url'] === 'https://tunnel.example.com/converse/support/telegram');
});

it('keeps the configured bot and its webhook secret', function (): void {
    config()->set('converse.connections.telegram.bot_token', '123:valid');
    config()->set('converse.connections.telegram.webhook_secret', 'existing-secret');

    fakeTelegram();

    $this->artisan('converse:setup', ['connection' => 'telegram'])
        ->expectsConfirmation('Keep using @support_bot?', 'yes')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->doesntExpectOutputToContain('@BotFather')
        ->assertSuccessful();

    expect(setupEnv())
        ->toContain('TELEGRAM_BOT_USERNAME="support_bot"')
        ->not->toContain('TELEGRAM_WEBHOOK_SECRET');

    Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/setWebhook')
        && $request['secret_token'] === 'existing-secret');
});

it('asks for a new token when the configured one stopped working', function (): void {
    config()->set('converse.connections.telegram.bot_token', '123:revoked');

    fakeTelegram();

    $this->artisan('converse:setup', ['connection' => 'telegram'])
        ->expectsOutputToContain('@BotFather')
        ->expectsQuestion('Bot token', '123:valid')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->assertSuccessful();

    expect(setupEnv())->toContain('TELEGRAM_BOT_TOKEN="123:valid"');
});

it('reminds you to copy the credentials to a different host', function (): void {
    fakeTelegram();

    $this->artisan('converse:setup', ['connection' => 'telegram'])
        ->expectsQuestion('Bot token', '123:valid')
        ->expectsQuestion('What is the public URL of your application?', 'https://acme.laravel.cloud')
        ->expectsOutputToContain('If [acme.laravel.cloud] is a separate deployment, set [TELEGRAM_BOT_TOKEN], [TELEGRAM_BOT_USERNAME] and [TELEGRAM_WEBHOOK_SECRET] there too.')
        ->assertSuccessful();
});

it('registers the webhook without an environment file when nothing changed', function (): void {
    File::delete($this->environment.'/.env');

    config()->set('converse.connections.telegram.bot_token', '123:valid');
    config()->set('converse.connections.telegram.bot_username', 'support_bot');
    config()->set('converse.connections.telegram.webhook_secret', 'existing-secret');

    fakeTelegram();

    $this->artisan('converse:setup', ['connection' => 'telegram'])
        ->expectsConfirmation('Keep using @support_bot?', 'yes')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->assertSuccessful();

    Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/setWebhook'));
});

it('refuses to register new credentials without an environment file', function (): void {
    File::delete($this->environment.'/.env');

    fakeTelegram();

    $this->artisan('converse:setup', ['connection' => 'telegram'])
        ->expectsQuestion('Bot token', '123:valid')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsOutputToContain('Cannot write to [')
        ->assertFailed();

    Http::assertNotSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/setWebhook'));
});

it('names the variables after the connection', function (): void {
    config()->set('converse.connections.telegram-sales', ['driver' => 'telegram']);

    Converse::bot('sales', MessageHandler::class)->connection('telegram-sales');

    fakeTelegram();

    $this->artisan('converse:setup', ['connection' => 'telegram-sales'])
        ->expectsQuestion('Bot token', '123:valid')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->assertSuccessful();

    expect(setupEnv())
        ->toContain('TELEGRAM_SALES_BOT_TOKEN="123:valid"')
        ->toContain('TELEGRAM_SALES_BOT_USERNAME="support_bot"')
        ->toContain('TELEGRAM_SALES_WEBHOOK_SECRET=');
});

it('forgets the resolved connection once the credentials change', function (): void {
    $before = app(ConverseManager::class)->instance('telegram');

    fakeTelegram();

    $this->artisan('converse:setup', ['connection' => 'telegram'])
        ->expectsQuestion('Bot token', '123:valid')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->assertSuccessful();

    expect(app(ConverseManager::class)->instance('telegram'))->not->toBe($before);
});
