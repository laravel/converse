<?php

declare(strict_types=1);

use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Enums\AttachmentType;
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

it('normalizes a slash command into a command event', function (): void {
    $events = iterator_to_array($this->driver->events(payload('whatsapp/command_message')));

    expect($events)->toHaveCount(1)
        ->and($events[0])->toBeInstanceOf(Command::class)
        ->and($events[0]->name())->toBe('ping')
        ->and($events[0]->text())->toBe('')
        ->and($events[0]->user()->id())->toBe('16505551234')
        ->and($events[0]->isDirectMessage())->toBeTrue()
        ->and($events[0]->eventId())->toBe('wamid.HBgLMTY1MDU1NTEyMzQVAgASGBQzQTRBNjU5OUFFRTAzODEwMTQ0RgA=');
});

it('normalizes reactions into reaction events', function (): void {
    $events = iterator_to_array($this->driver->events(payload('whatsapp/reaction_message')));

    expect($events)->toHaveCount(1)
        ->and($events[0])->toBeInstanceOf(Reaction::class)
        ->and($events[0]->emoji())->toBe('👍')
        ->and($events[0]->messageId())->toBe('wamid.target-message')
        ->and($events[0]->isAdded())->toBeTrue()
        ->and($events[0]->isDirectMessage())->toBeTrue();
});

it('normalizes interactive replies into action events', function (): void {
    $events = iterator_to_array($this->driver->events(payload('whatsapp/interactive_reply')));

    expect($events)->toHaveCount(1)
        ->and($events[0])->toBeInstanceOf(Action::class)
        ->and($events[0]->actionId())->toBe('approve')
        ->and($events[0]->value())->toBe('1234')
        ->and($events[0]->isDirectMessage())->toBeTrue();
});

it('normalizes media messages into attachments', function (): void {
    $events = iterator_to_array($this->driver->events(payload('whatsapp/image_message')));

    expect($events)->toHaveCount(1)
        ->and($events[0])->toBeInstanceOf(Message::class)
        ->and($events[0]->text())->toBe('Look at this')
        ->and($events[0]->attachments())->toHaveCount(1)
        ->and($events[0]->attachments()->first()->type())->toBe(AttachmentType::Image)
        ->and($events[0]->attachments()->first()->id())->toBe('media-image-1')
        ->and($events[0]->attachments()->first()->mimeType())->toBe('image/jpeg');
});

it('normalizes shared locations into text messages', function (): void {
    $events = iterator_to_array($this->driver->events(payload('whatsapp/location_message')));

    expect($events)->toHaveCount(1)
        ->and($events[0])->toBeInstanceOf(Message::class)
        ->and($events[0]->text())->toContain('Shared a location')
        ->and($events[0]->text())->toContain('Meta HQ')
        ->and($events[0]->text())->toContain('latitude: 37.483847')
        ->and($events[0]->text())->toContain('longitude: -122.148736');
});

it('normalizes shared contacts into text messages', function (): void {
    $events = iterator_to_array($this->driver->events(payload('whatsapp/contacts_message')));

    expect($events)->toHaveCount(1)
        ->and($events[0])->toBeInstanceOf(Message::class)
        ->and($events[0]->text())->toBe("Shared contact(s)\nTaylor Otwell: +1 555 0100");
});

it('ignores delivery status webhooks', function (): void {
    expect(iterator_to_array($this->driver->events(payload('whatsapp/status'))))->toBeEmpty();
});
