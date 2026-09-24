<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Drivers\Slack\SlackDriver;
use Laravel\Converse\Drivers\Telegram\TelegramDriver;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Exceptions\ShouldNotHappenException;

it('reports the capabilities of every platform driver', function (Driver $driver, array $expected): void {
    expect(array_values(array_map(
        fn (Capability $capability): string => $capability->value,
        array_filter(Capability::cases(), fn (Capability $capability): bool => $capability->supportedBy($driver)),
    )))->toBe($expected);
})->with([
    'slack' => [new SlackDriver(['name' => 'slack']), [
        'add-reaction',
        'create-inline-response',
        'delete-message',
        'edit-message',
        'find-channel',
        'find-user',
        'get-attachment',
        'get-channel',
        'get-user',
        'list-messages',
        'open-direct-message',
        'remove-reaction',
        'send-attachment',
        'send-ephemeral-message',
        'update-status',
    ]],
    'telegram' => [new TelegramDriver(['name' => 'telegram']), [
        'add-reaction',
        'delete-message',
        'edit-message',
        'find-channel',
        'get-attachment',
        'get-channel',
        'open-direct-message',
        'remove-reaction',
        'send-attachment',
        'update-status',
    ]],
]);

it('labels every capability for unsupported operation messages', function (): void {
    expect(array_map(fn (Capability $capability): string => $capability->label(), Capability::cases()))
        ->each->not->toBeEmpty();
});

it('names every driver contract after the capability it backs', function (Capability $capability): void {
    $contract = 'Laravel\\Converse\\Contracts\\Drivers\\Supports'.Str::plural($capability->name);

    expect(interface_exists($contract))->toBeTrue("Expected the contract [{$contract}] to exist.")
        ->and($capability->supportedBy(Mockery::mock($contract)))->toBeTrue()
        ->and($capability->supportedBy(Mockery::mock(Driver::class)))->toBeFalse();
})->with(fn (): array => array_map(fn (Capability $capability): array => [$capability], Capability::cases()));

it('backs every driver contract with a capability', function (): void {
    $contracts = collect(glob(__DIR__.'/../../../src/Contracts/Drivers/Supports*.php'))
        ->map(fn (string $path): string => basename($path, '.php'))
        ->sort()
        ->values()
        ->all();

    $expected = collect(Capability::cases())
        ->map(fn (Capability $capability): string => 'Supports'.Str::plural($capability->name))
        ->sort()
        ->values()
        ->all();

    expect($contracts)->toBe($expected);
});

it('resolves every capability from the contract that backs it', function (Capability $capability): void {
    expect(Capability::fromContract($capability->contract()))->toBe($capability);
})->with(fn (): array => array_map(fn (Capability $capability): array => [$capability], Capability::cases()));

it('rejects a contract that backs no capability', function (): void {
    Capability::fromContract(Driver::class);
})->throws(ShouldNotHappenException::class, 'No capability is backed by [Laravel\\Converse\\Contracts\\Drivers\\Driver].');
