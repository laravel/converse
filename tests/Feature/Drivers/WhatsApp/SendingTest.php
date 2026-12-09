<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Exceptions\RateLimitedException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\Thread;

beforeEach(function (): void {
    config()->set('converse.connections.whatsapp.access_token', 'access-token');
    config()->set('converse.connections.whatsapp.phone_number_id', '106540352242922');
    config()->set('converse.connections.whatsapp.app_secret', 'app-secret');
    config()->set('converse.connections.whatsapp.verify_token', 'verify-me');

    $this->driver = Converse::connection('whatsapp');
    $this->thread = new Thread('whatsapp', '16505551234', directMessage: true);
});

it('posts text messages through the Cloud API', function (): void {
    Http::fake([
        'graph.facebook.com/*' => Http::response([
            'messaging_product' => 'whatsapp',
            'messages' => [['id' => 'wamid.reply-1']],
        ]),
    ]);

    $sent = $this->driver->sendMessage($this->thread, Markdown::make('**Done**'));

    expect($sent->id())->toBe('wamid.reply-1');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://graph.facebook.com/v22.0/106540352242922/messages'
        && $request->hasHeader('Authorization', 'Bearer access-token')
        && $request['messaging_product'] === 'whatsapp'
        && $request['to'] === '16505551234'
        && $request['type'] === 'text'
        && $request['text']['body'] === '**Done**');
});

it('reports failed API calls and rate limits', function (): void {
    Http::fake([
        'graph.facebook.com/*' => Http::sequence()
            ->push(['error' => ['message' => 'Invalid OAuth access token.']], 401)
            ->push([], 429, ['Retry-After' => '30']),
    ]);

    expect(fn () => $this->driver->sendMessage($this->thread, 'Hi'))
        ->toThrow(DriverRequestException::class, 'status [401] and error [Invalid OAuth access token.]')
        ->and(fn () => $this->driver->sendMessage($this->thread, 'Hi'))->toThrow(function (RateLimitedException $exception): void {
            expect($exception->retryAfter())->toBe(30);
        });
});
