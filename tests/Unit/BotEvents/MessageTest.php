<?php

declare(strict_types=1);

use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Drivers\Telegram\TelegramDriver;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Exceptions\InvalidIdentifierException;
use Laravel\Converse\Exceptions\UnsupportedCapabilityException;
use Laravel\Converse\Tests\Fixtures\BareReactingDriver;
use Laravel\Converse\Tests\Fixtures\ReactingDriver;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

it('serializes message data without its resolved thread', function (): void {
    config()->set('converse.connections.telegram.bot_token', 'test-token');

    $message = Message::make(
        thread: new Thread('telegram', '12345'),
        text: 'Latest',
        user: new User('1', isBot: true),
        sentAt: new DateTimeImmutable('@1700000000'),
    )->withDirectMessage()->withId('12345:55')->withEventId('100001')->withEditedAt(new DateTimeImmutable('@1700000010'));
    $thread = new Thread('telegram', '12345');
    $message = $message
        ->withOthers(collect([Message::make($message->thread(), 'Earlier', new User('2'), new DateTimeImmutable)]))
        ->withThread($thread);

    $serialized = serialize($message);
    $restored = unserialize($serialized);

    expect($serialized)->not->toContain(TelegramDriver::class)
        ->and($restored)->toBeInstanceOf(Message::class)
        ->and($restored->id())->toBe('12345:55')
        ->and($restored->eventId())->toBe('100001')
        ->and($restored->sentAt()->getTimestamp())->toBe(1700000000)
        ->and($restored->editedAt()?->getTimestamp())->toBe(1700000010)
        ->and($restored->user()->isBot())->toBeTrue()
        ->and($restored->others()[0]->text())->toBe('Earlier')
        ->and($restored->thread())->not->toBe($thread);
});

it('assembles the turn it covers, driving message last', function (): void {
    $thread = new Thread('telegram', '12345');
    $message = Message::make($thread, 'Newest', new User('1'), new DateTimeImmutable)->withOthers(collect([
        Message::make($thread, 'First', new User('1'), new DateTimeImmutable),
        Message::make($thread, 'Second', new User('1'), new DateTimeImmutable),
    ]));

    expect($message->batch()->map(fn (Message $message): string => $message->text())->all())->toBe(['First', 'Second', 'Newest'])
        ->and(Message::make($thread, 'Only', new User('1'), new DateTimeImmutable)->batch()->map(fn (Message $message): string => $message->text())->all())->toBe(['Only']);
});

it('converts messages to Laravel arrays and JSON', function (): void {
    $message = Message::make(
        thread: new Thread('telegram', '12345', '9'),
        text: 'Hello',
        user: new User('1', 'Jane', 'jane'),
        sentAt: new DateTimeImmutable('2026-08-09T10:20:30+00:00'),
    )->withMention()->withId('12345:55')->withEventId('100001');

    $array = $message->toArray();
    $json = json_encode($message, JSON_THROW_ON_ERROR);

    expect($array['thread_id'])->toBe([
        'connection' => 'telegram',
        'channel' => '12345',
        'id' => '9',
        'user' => null,
        'direct_message' => false,
        'bot' => null,
    ])->and($array['user']['is_self'])->toBeFalse()
        ->and($array['is_mention'])->toBeTrue()
        ->and($array['sent_at'])->toBe('2026-08-09T10:20:30+00:00')
        ->and($json)->toContain('"event_id":"100001"');
});

it('derives a new message instead of rewriting the one it was given', function (): void {
    $thread = new Thread('telegram', '12345');
    $message = Message::make($thread, 'Newest', new User('1'), new DateTimeImmutable);

    $derived = $message
        ->withText('Rewritten')
        ->withThread(new Thread('telegram', '67890'))
        ->withStorageId(7)
        ->withOthers(collect([Message::make($thread, 'Earlier', new User('1'), new DateTimeImmutable)]))
        ->withAttachments(collect(), collect([new Attachment(AttachmentType::Audio, name: 'voice.ogg', unavailable: 'unreadable')]));

    expect($message->text())->toBe('Newest')
        ->and($message->thread())->toBe($thread)
        ->and($message->storageId())->toBeNull()
        ->and($message->others())->toBeEmpty()
        ->and($message->unavailableAttachments())->toBeEmpty()
        ->and($derived)->not->toBe($message)
        ->and($derived->text())->toBe('Rewritten')
        ->and($derived->thread()->channel()->id())->toBe('67890')
        ->and($derived->storageId())->toBe(7)
        ->and($derived->others())->toHaveCount(1)
        ->and($derived->unavailableAttachments())->toHaveCount(1);
});

it('reacts to itself through its own thread', function (): void {
    $driver = new ReactingDriver(['name' => 'custom']);
    bindConnection($driver, 'custom');
    $thread = new Thread('custom', 'C1');
    $message = Message::make($thread, 'Deploy?', new User('U1'), new DateTimeImmutable)->withId('M1');

    $message->addReaction(Emoji::ThumbsUp);
    $message->removeReaction(Emoji::ThumbsUp);

    expect($driver->reactions)->toBe([[$thread, 'M1', Emoji::ThumbsUp]])
        ->and($driver->removedReactions)->toBe([[$thread, 'M1', Emoji::ThumbsUp]]);
});

it('reports unsupported reactions through the driver capabilities', function (): void {
    bindConnection(new BareReactingDriver(['name' => 'bare']), 'bare');
    $message = Message::make(new Thread('bare', 'C1'), 'Deploy?', new User('U1'), new DateTimeImmutable)->withId('M1');

    expect(fn () => $message->addReaction(Emoji::ThumbsUp))
        ->toThrow(UnsupportedCapabilityException::class, 'The [bare] connection does not support adding reactions.')
        ->and(fn () => $message->removeReaction(Emoji::ThumbsUp))
        ->toThrow(UnsupportedCapabilityException::class, 'The [bare] connection does not support removing reactions.');
});

it('refuses to react to a message the platform never identified', function (): void {
    $driver = new ReactingDriver(['name' => 'custom']);
    bindConnection($driver, 'custom');
    $message = Message::make(new Thread('custom', 'C1'), 'Summarize yesterday', User::anonymous(), new DateTimeImmutable)->withScheduled();

    expect(fn () => $message->addReaction(Emoji::ThumbsUp))
        ->toThrow(InvalidIdentifierException::class, 'Cannot reference a message without an ID.')
        ->and(fn () => $message->removeReaction(Emoji::ThumbsUp))
        ->toThrow(InvalidIdentifierException::class, 'Cannot reference a message without an ID.')
        ->and($driver->reactions)->toBeEmpty()
        ->and($driver->removedReactions)->toBeEmpty();
});

it('builds a scheduled message from the system', function (): void {
    $message = Message::scheduled(new Thread('slack', 'D1', directMessage: true), 'Summarize yesterday', 'schedule:support:digest');

    expect($message->user()->isAnonymous())->toBeTrue()
        ->and($message->isScheduled())->toBeTrue()
        ->and($message->isDirectMessage())->toBeTrue()
        ->and($message->id())->toBe('schedule:support:digest');
});

it('derives message flags and identifiers without rewriting the original', function (): void {
    $message = Message::make(new Thread('slack', 'C1'), 'Hi', new User('U1'), new DateTimeImmutable);

    $derived = $message->withMention()->withDirectMessage()->withScheduled()->withId('M1')->withEventId('E1')->withEditedAt(new DateTimeImmutable);

    expect($message->isMention())->toBeFalse()
        ->and($message->id())->toBeNull()
        ->and($message->isEdited())->toBeFalse()
        ->and($derived->isMention())->toBeTrue()
        ->and($derived->isDirectMessage())->toBeTrue()
        ->and($derived->isScheduled())->toBeTrue()
        ->and($derived->id())->toBe('M1')
        ->and($derived->eventId())->toBe('E1')
        ->and($derived->isEdited())->toBeTrue();
});
