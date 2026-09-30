<?php

declare(strict_types=1);

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

it('derives its routing data from the updated message', function (): void {
    $message = Message::make(
        new Thread('slack', 'C1', 'T1'),
        'Updated',
        new User('U1'),
        new DateTimeImmutable,
    )->withId('M1')->withEventId('E1');
    $event = new MessageUpdated($message);

    expect($event->thread())->toBe($message->thread())
        ->and($event->user())->toBe($message->user())
        ->and($event->message()->id())->toBe('M1')
        ->and($event->eventId())->toBe('E1');
});

it('serializes without its resolved thread', function (): void {
    $message = Message::make(new Thread('slack', 'C1', 'T1'), 'Updated', new User('U1'), new DateTimeImmutable)->withId('M1')->withEventId('E1');
    $event = new MessageUpdated($message);
    $event = $event->withThread($message->thread());

    $restored = unserialize(serialize($event));

    expect($restored)->toBeInstanceOf(MessageUpdated::class)
        ->and($restored->message()->text())->toBe('Updated');
});

it('keeps the updated message in step with the thread it was rebound to', function (): void {
    $message = Message::make(new Thread('slack', 'C1', 'T1'), 'Updated', new User('U1'), new DateTimeImmutable)->withId('M1');
    $event = new MessageUpdated($message);

    $rebound = $event->withThread($message->thread()->withBot('support'));

    expect($rebound->thread()->bot())->toBe('support')
        ->and($rebound->message()->thread()->bot())->toBe('support');
});
