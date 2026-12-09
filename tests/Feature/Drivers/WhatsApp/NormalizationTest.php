<?php

declare(strict_types=1);

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;

beforeEach(function (): void {
    config()->set('converse.connections.whatsapp.access_token', 'access-token');
    config()->set('converse.connections.whatsapp.phone_number_id', '106540352242922');
    config()->set('converse.connections.whatsapp.app_secret', 'app-secret');
    config()->set('converse.connections.whatsapp.verify_token', 'verify-me');

    $this->driver = Converse::connection('whatsapp');
});

it('normalizes a text message into a direct message event', function (): void {
    $events = iterator_to_array($this->driver->events(payload('whatsapp/text_message')));

    expect($events)->toHaveCount(1)
        ->and($events[0])->toBeInstanceOf(Message::class)
        ->and($events[0]->text())->toBe('Hello there')
        ->and($events[0]->user()->id())->toBe('16505551234')
        ->and($events[0]->user()->name())->toBe('Jane Doe')
        ->and($events[0]->thread()->channel()->id())->toBe('16505551234')
        ->and($events[0]->thread()->isDirectMessage())->toBeTrue()
        ->and($events[0]->isDirectMessage())->toBeTrue()
        ->and($events[0]->id())->toBe('wamid.HBgLMTY1MDU1NTEyMzQVAgASGBQzQTRBNjU5OUFFRTAzODEwMTQ0RgA=')
        ->and($events[0]->sentAt()->getTimestamp())->toBe(1700000000);
});

it('ignores delivery status webhooks', function (): void {
    expect(iterator_to_array($this->driver->events(payload('whatsapp/status'))))->toBeEmpty();
});
