<?php

declare(strict_types=1);

use Laravel\Converse\User;

it('serializes to an array and to JSON', function (): void {
    $user = new User('U1', 'Taylor', 'taylor');

    expect($user->toArray())->toBe([
        'id' => 'U1',
        'name' => 'Taylor',
        'username' => 'taylor',
        'is_bot' => false,
        'is_self' => false,
    ])
        ->and(json_decode(json_encode($user, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR))
        ->toBe($user->toArray());
});

it('represents the absence of a user', function (): void {
    expect(User::anonymous()->isAnonymous())->toBeTrue()
        ->and(User::anonymous()->id())->toBeEmpty()
        ->and(new User('U1')->isAnonymous())->toBeFalse();
});
