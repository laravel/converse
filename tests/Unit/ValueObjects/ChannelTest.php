<?php

declare(strict_types=1);

use Laravel\Converse\Channel;

it('serializes to an array and to JSON', function (): void {
    $channel = new Channel('C123', 'general');

    expect($channel->toArray())->toBe([
        'id' => 'C123',
        'name' => 'general',
    ])
        ->and(json_decode(json_encode($channel, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR))
        ->toBe($channel->toArray());
});

it('leaves everything the platform did not report unresolved', function (): void {
    $channel = new Channel('C123');

    expect($channel->name())->toBeNull()
        ->and($channel->isDirectMessage())->toBeNull()
        ->and($channel->memberCount())->toBeNull();
});

it('casts to the channel identifier', function (): void {
    expect((string) new Channel('C123'))->toBe('C123');
});
