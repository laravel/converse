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
    File::put($this->environment.'/.env', "APP_KEY=base64:key\nWHATSAPP_ACCESS_TOKEN=\n");

    $this->app->useEnvironmentPath($this->environment);

    config()->set('app.url', 'https://bots.example.com');
    config()->set('converse.connections.whatsapp', ['driver' => 'whatsapp']);

    Converse::bot('support', MessageHandler::class)->connection('whatsapp');

    Http::fake(function (ClientRequest $request) {
        if (! str_contains($request->url(), 'graph.facebook.com')) {
            return Http::response('', 404);
        }

        if ($request->method() === 'POST' && str_contains($request->url(), '/subscribed_apps')) {
            return str_contains($request->url(), '/102290129340398/')
                && $request->hasHeader('Authorization', 'Bearer valid-token')
                ? Http::response(['success' => true])
                : Http::response(['error' => ['message' => 'Unsupported post request.']], 400);
        }

        return str_contains($request->url(), '/106540352242922')
            && $request->hasHeader('Authorization', 'Bearer valid-token')
            ? Http::response(['id' => '106540352242922'])
            : Http::response(['error' => ['message' => 'Invalid OAuth access token.']], 401);
    });
});

afterEach(function (): void {
    File::deleteDirectory($this->environment);
});

it('connects a bot, subscribes the app, and generates a verify token when left blank', function (): void {
    $this->artisan('converse:setup', ['connection' => 'whatsapp'])
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsOutputToContain('Connect WhatsApp Cloud API')
        ->expectsQuestion('What is your Phone number ID?', '106540352242922')
        ->expectsQuestion('What is your access token?', 'valid-token')
        ->expectsQuestion('What is your App Secret?', 'app-secret')
        ->expectsQuestion('What is your WhatsApp Business Account ID?', '102290129340398')
        ->expectsQuestion('What Verify Token should Meta send?', '')
        ->expectsOutputToContain('Subscribed this app to WhatsApp Business Account')
        ->expectsOutputToContain('Your WhatsApp bot is ready')
        ->expectsOutputToContain('Paste Verify Token')
        ->assertSuccessful();

    expect(File::get($this->environment.'/.env'))
        ->toContain('WHATSAPP_ACCESS_TOKEN="valid-token"')
        ->toContain('WHATSAPP_PHONE_NUMBER_ID=106540352242922')
        ->toContain('WHATSAPP_BUSINESS_ACCOUNT_ID=102290129340398')
        ->toContain('WHATSAPP_APP_SECRET="app-secret"')
        ->toMatch('/WHATSAPP_VERIFY_TOKEN="?[^"\s]{40}"?/');

    Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://graph.facebook.com/v22.0/102290129340398/subscribed_apps');
});

it('accepts a custom verify token', function (): void {
    $this->artisan('converse:setup', ['connection' => 'whatsapp'])
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsQuestion('What is your Phone number ID?', '106540352242922')
        ->expectsQuestion('What is your access token?', 'valid-token')
        ->expectsQuestion('What is your App Secret?', 'app-secret')
        ->expectsQuestion('What is your WhatsApp Business Account ID?', '102290129340398')
        ->expectsQuestion('What Verify Token should Meta send?', 'converse-local-verify')
        ->expectsOutputToContain('Paste Verify Token [converse-local-verify]')
        ->assertSuccessful();

    expect(File::get($this->environment.'/.env'))->toContain('WHATSAPP_VERIFY_TOKEN="converse-local-verify"');
});

it('defaults to an existing verify token when one is already configured', function (): void {
    File::put($this->environment.'/.env', "APP_KEY=base64:key\nWHATSAPP_VERIFY_TOKEN=\"keep-me\"\n");
    config()->set('converse.connections.whatsapp.verify_token', 'keep-me');

    $this->artisan('converse:setup', ['connection' => 'whatsapp'])
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsQuestion('What is your Phone number ID?', '106540352242922')
        ->expectsQuestion('What is your access token?', 'valid-token')
        ->expectsQuestion('What is your App Secret?', 'app-secret')
        ->expectsQuestion('What is your WhatsApp Business Account ID?', '102290129340398')
        ->expectsQuestion('What Verify Token should Meta send?', 'keep-me')
        ->expectsOutputToContain('Paste Verify Token [keep-me]')
        ->assertSuccessful();

    expect(File::get($this->environment.'/.env'))->toContain('WHATSAPP_VERIFY_TOKEN="keep-me"');
});

it('notes when the WhatsApp Business Account cannot be subscribed', function (): void {
    $this->artisan('converse:setup', ['connection' => 'whatsapp'])
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsQuestion('What is your Phone number ID?', '106540352242922')
        ->expectsQuestion('What is your access token?', 'valid-token')
        ->expectsQuestion('What is your App Secret?', 'app-secret')
        ->expectsQuestion('What is your WhatsApp Business Account ID?', '000000000000000')
        ->expectsQuestion('What Verify Token should Meta send?', 'verify-me')
        ->expectsOutputToContain('Could not subscribe this app to WhatsApp Business Account')
        ->assertSuccessful();
});

it('asks again when WhatsApp rejects the credentials', function (): void {
    $this->artisan('converse:setup', ['connection' => 'whatsapp'])
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsQuestion('What is your Phone number ID?', '106540352242922')
        ->expectsQuestion('What is your access token?', 'wrong-token')
        ->expectsQuestion('What is your App Secret?', 'app-secret')
        ->expectsOutputToContain('WhatsApp rejected these credentials.')
        ->expectsQuestion('What is your Phone number ID?', '106540352242922')
        ->expectsQuestion('What is your access token?', 'valid-token')
        ->expectsQuestion('What is your App Secret?', 'app-secret')
        ->expectsQuestion('What is your WhatsApp Business Account ID?', '102290129340398')
        ->expectsQuestion('What Verify Token should Meta send?', 'generated-by-test')
        ->assertSuccessful();
});
