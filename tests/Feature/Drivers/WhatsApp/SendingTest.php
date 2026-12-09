<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Attachment;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Exceptions\DriverException;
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

it('posts text messages through the Cloud API with WhatsApp formatting', function (): void {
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
        && $request['text']['body'] === '*Done*'
        && $request['text']['preview_url'] === false);
});

it('enables link previews when the body contains a URL', function (): void {
    Http::fake([
        'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.preview']]]),
    ]);

    $this->driver->sendMessage($this->thread, 'See https://example.com');

    Http::assertSent(fn ($request): bool => $request['text']['preview_url'] === true
        && $request['text']['body'] === 'See https://example.com');
});

it('posts interactive reply buttons for cards', function (): void {
    Http::fake([
        'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.card']]]),
    ]);

    $this->driver->sendMessage($this->thread, Card::make('Review')->add(Actions::make(
        Button::make('approve')->withLabel('Approve'),
    )));

    Http::assertSent(fn ($request): bool => $request['type'] === 'interactive'
        && $request['interactive']['type'] === 'button'
        && $request['interactive']['action']['buttons'][0]['reply']['id'] === 'approve');
});

it('marks the last inbound message as read and shows typing', function (): void {
    Http::fake([
        'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.typing']]]),
    ]);

    iterator_to_array($this->driver->events(payload('whatsapp/text_message')));

    $this->driver->updateStatus($this->thread, ThreadStatus::Thinking);

    Http::assertSent(fn ($request): bool => $request['status'] === 'read'
        && $request['message_id'] === 'wamid.HBgLMTY1MDU1NTEyMzQVAgASGBQzQTRBNjU5OUFFRTAzODEwMTQ0RgA='
        && $request['typing_indicator'] === ['type' => 'text']);
});

it('no-ops updateStatus when idle or no inbound message is remembered', function (): void {
    Http::fake();

    $this->driver->updateStatus($this->thread, ThreadStatus::Idle);
    $this->driver->updateStatus($this->thread, ThreadStatus::Thinking);

    Http::assertNothingSent();
});

it('adds and removes reactions', function (): void {
    Http::fake([
        'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.reaction']]]),
    ]);

    $this->driver->addReaction($this->thread, 'wamid.target', Emoji::ThumbsUp);
    $this->driver->removeReaction($this->thread, 'wamid.target', Emoji::ThumbsUp);

    Http::assertSent(fn ($request): bool => $request['type'] === 'reaction'
        && $request['reaction'] === ['message_id' => 'wamid.target', 'emoji' => '👍']);
    Http::assertSent(fn ($request): bool => $request['type'] === 'reaction'
        && $request['reaction'] === ['message_id' => 'wamid.target', 'emoji' => '']);
});

it('rejects unknown reaction shortcodes before calling the API', function (): void {
    Http::fake();

    expect(fn () => $this->driver->addReaction($this->thread, 'wamid.target', ':unicorn_face:'))
        ->toThrow(DriverException::class, 'known Converse Emoji shortcode');

    Http::assertNothingSent();
});

it('sends remote attachments by link', function (): void {
    Http::fake([
        'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.media']]]),
    ]);

    $sent = $this->driver->sendAttachment(
        $this->thread,
        Attachment::fromUrl('https://example.com/photo.jpg', 'photo.jpg', 'image/jpeg'),
        'Caption',
    );

    expect($sent->id())->toBe('wamid.media');

    Http::assertSent(fn ($request): bool => $request['type'] === 'image'
        && $request['image'] === ['link' => 'https://example.com/photo.jpg', 'caption' => 'Caption']);
});

it('sends webp attachments as images', function (): void {
    Http::fake([
        'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.webp']]]),
    ]);

    $this->driver->sendAttachment(
        $this->thread,
        Attachment::fromUrl('https://example.com/photo.webp', 'photo.webp', 'image/webp'),
    );

    Http::assertSent(fn ($request): bool => $request['type'] === 'image'
        && $request['image'] === ['link' => 'https://example.com/photo.webp']);
});

it('sends stickers through a raw WhatsApp payload', function (): void {
    Http::fake([
        'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.sticker']]]),
    ]);

    $this->driver->sendMessage($this->thread, Card::make()->withRaw('whatsapp', [
        'type' => 'sticker',
        'sticker' => ['link' => 'https://raw.githubusercontent.com/WhatsApp/stickers/main/Android/app/src/main/assets/1/01_Cuppy_smile.webp'],
    ]));

    Http::assertSent(fn ($request): bool => $request['type'] === 'sticker'
        && $request['sticker']['link'] === 'https://raw.githubusercontent.com/WhatsApp/stickers/main/Android/app/src/main/assets/1/01_Cuppy_smile.webp');
});

it('sends location and contact cards through raw WhatsApp payloads', function (): void {
    Http::fake([
        'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.raw']]]),
    ]);

    $this->driver->sendMessage($this->thread, Card::make()->withRaw('whatsapp', [
        'type' => 'location',
        'location' => [
            'latitude' => 37.48,
            'longitude' => -122.14,
            'name' => 'HQ',
        ],
    ]));

    Http::assertSent(fn ($request): bool => $request['type'] === 'location'
        && $request['location']['name'] === 'HQ');
});

it('downloads attachments through the Graph media URL', function (): void {
    Http::fake([
        'https://graph.facebook.com/v22.0/media-1' => Http::response([
            'url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=media-1',
            'mime_type' => 'image/jpeg',
        ]),
        'https://lookaside.fbsbx.com/*' => Http::response('binary-image'),
    ]);

    $contents = $this->driver->downloadAttachment(
        new Attachment(type: AttachmentType::Image, id: 'media-1'),
        maxBytes: 1024,
        timeout: 5,
    );

    expect($contents)->toBe('binary-image');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://graph.facebook.com/v22.0/media-1'
        && $request->hasHeader('Authorization', 'Bearer access-token'));
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'lookaside.fbsbx.com')
        && $request->hasHeader('Authorization', 'Bearer access-token'));
});

it('opens a direct message thread for a phone id', function (): void {
    $thread = $this->driver->openDirectMessage('15551234567');

    expect($thread->channel()->id())->toBe('15551234567')
        ->and($thread->isDirectMessage())->toBeTrue()
        ->and($thread->connection())->toBe('whatsapp');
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
