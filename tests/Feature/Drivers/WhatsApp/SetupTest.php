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

    Http::fake(['graph.facebook.com/*' => fn (ClientRequest $request) => str_contains($request->url(), '/106540352242922')
        && $request->hasHeader('Authorization', 'Bearer valid-token')
        ? Http::response(['id' => '106540352242922'])
        : Http::response(['error' => ['message' => 'Invalid OAuth access token.']], 401)]);
});

afterEach(function (): void {
    File::deleteDirectory($this->environment);
});

it('connects a bot after WhatsApp accepts its credentials', function (): void {
    $this->artisan('converse:setup', ['connection' => 'whatsapp'])
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsOutputToContain('Connect WhatsApp Cloud API')
        ->expectsQuestion('What is your Phone number ID?', '106540352242922')
        ->expectsQuestion('What is your access token?', 'valid-token')
        ->expectsQuestion('What is your App Secret?', 'app-secret')
        ->expectsQuestion('What Verify Token should Meta send?', 'verify-me')
        ->expectsOutputToContain('Your WhatsApp bot is ready')
        ->assertSuccessful();

    expect(File::get($this->environment.'/.env'))
        ->toContain('WHATSAPP_ACCESS_TOKEN="valid-token"')
        ->toContain('WHATSAPP_PHONE_NUMBER_ID=106540352242922')
        ->toContain('WHATSAPP_APP_SECRET="app-secret"')
        ->toContain('WHATSAPP_VERIFY_TOKEN="verify-me"');
});

it('asks again when WhatsApp rejects the credentials', function (): void {
    $this->artisan('converse:setup', ['connection' => 'whatsapp'])
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsQuestion('What is your Phone number ID?', '106540352242922')
        ->expectsQuestion('What is your access token?', 'wrong-token')
        ->expectsQuestion('What is your App Secret?', 'app-secret')
        ->expectsQuestion('What Verify Token should Meta send?', 'verify-me')
        ->expectsOutputToContain('WhatsApp rejected these credentials.')
        ->expectsQuestion('What is your Phone number ID?', '106540352242922')
        ->expectsQuestion('What is your access token?', 'valid-token')
        ->expectsQuestion('What is your App Secret?', 'app-secret')
        ->expectsQuestion('What Verify Token should Meta send?', 'verify-me')
        ->assertSuccessful();
});
