<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\HandlesMessages;
use Laravel\Converse\Facades\Converse;

class RegisteredWebhookBot implements HandlesMessages
{
    public function handleMessage(Message $message): void
    {
        //
    }
}

beforeEach(function (): void {
    URL::forceRootUrl('https://example.com');
    URL::forceScheme('https');

    config()->set('converse.connections.telegram.bot_token', 'secret-bot-token');
    config()->set('converse.connections.telegram.webhook_secret', 'shh');

    Converse::bot('support', RegisteredWebhookBot::class)->connection('telegram', 'slack');
});

it('registers the bot webhook route with Telegram', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);

    $this->artisan('converse:webhook-register', ['bot' => 'support', 'connection' => 'telegram'])
        ->expectsOutputToContain('Webhook [https://example.com/converse/support/telegram] registered on [telegram].')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.telegram.org/botsecret-bot-token/setWebhook'
        && $request['url'] === 'https://example.com/converse/support/telegram'
        && $request['secret_token'] === 'shh'
        && $request['allowed_updates'] === ['message', 'edited_message', 'channel_post', 'edited_channel_post', 'callback_query', 'message_reaction']);
});

it('registers the URL given to it', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);

    $this->artisan('converse:webhook-register', ['bot' => 'support', 'connection' => 'telegram', '--url' => 'https://tunnel.test/converse/support/telegram'])
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request['url'] === 'https://tunnel.test/converse/support/telegram');
});

it('refuses to register a webhook without a secret', function (): void {
    Http::fake();

    config()->set('converse.connections.telegram.webhook_secret');

    $this->artisan('converse:webhook-register', ['bot' => 'support', 'connection' => 'telegram'])
        ->expectsOutputToContain('php artisan converse:webhook-secret telegram')
        ->assertFailed();

    Http::assertNothingSent();
});

it('reports a rejected registration without leaking the token', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Bad Request: bad webhook'], 400)]);

    $this->artisan('converse:webhook-register', ['bot' => 'support', 'connection' => 'telegram'])
        ->expectsOutputToContain('Bad Request: bad webhook')
        ->doesntExpectOutputToContain('secret-bot-token')
        ->assertFailed();
});

it('points platforms it cannot register on to their settings', function (): void {
    Http::fake();

    $this->artisan('converse:webhook-register', ['bot' => 'support', 'connection' => 'slack'])
        ->expectsOutputToContain("Add [https://example.com/converse/support/slack] to the platform's settings instead.")
        ->assertFailed();

    Http::assertNothingSent();
});

it('refuses bots that are not registered', function (): void {
    $this->artisan('converse:webhook-register', ['bot' => 'nope', 'connection' => 'telegram'])
        ->expectsOutputToContain('Bot [nope] is not registered.')
        ->assertFailed();
});

it('refuses connections the bot is not bound to', function (): void {
    $this->artisan('converse:webhook-register', ['bot' => 'support', 'connection' => 'github'])
        ->expectsOutputToContain('Bot [support] is not bound to the [github] connection.')
        ->assertFailed();
});
