<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Drivers\Github\GithubDriver;
use Laravel\Converse\Drivers\Slack\SlackDriver;
use Laravel\Converse\Drivers\Teams\TeamsDriver;
use Laravel\Converse\Drivers\Telegram\TelegramDriver;
use Laravel\Converse\Drivers\WhatsApp\WhatsAppDriver;
use Laravel\Converse\Enums\Capability;

it('reports the capabilities of every platform driver', function (Driver $driver, array $expected): void {
    expect(array_values(array_map(
        fn (Capability $capability): string => $capability->value,
        array_filter(Capability::cases(), fn (Capability $capability): bool => $capability->supportedBy($driver)),
    )))->toBe($expected);
})->with([
    'slack' => [new SlackDriver(['name' => 'slack']), [
        'add-reaction',
        'delete-message',
        'download-attachment',
        'edit-message',
        'find-channel',
        'find-user',
        'get-channel',
        'get-user',
        'list-messages',
        'open-direct-message',
        'remove-reaction',
        'send-attachment',
        'send-ephemeral-message',
        'update-status',
    ]],
    'github' => [new GithubDriver(['name' => 'github']), [
        'add-reaction',
        'delete-message',
        'edit-message',
        'find-channel',
        'find-user',
        'get-channel',
        'get-user',
        'list-messages',
        'remove-reaction',
    ]],
    'telegram' => [new TelegramDriver(['name' => 'telegram']), [
        'add-reaction',
        'delete-message',
        'download-attachment',
        'edit-message',
        'find-channel',
        'get-channel',
        'open-direct-message',
        'remove-reaction',
        'send-attachment',
        'update-status',
    ]],
    'teams' => [new TeamsDriver(['name' => 'teams']), [
        'delete-message',
        'edit-message',
        'update-status',
    ]],
    'whatsapp' => [new WhatsAppDriver(['name' => 'whatsapp']), [
        'add-reaction',
        'download-attachment',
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

it('backs every user-facing driver contract with a capability', function (): void {
    $contracts = collect(glob(__DIR__.'/../../../src/Contracts/Drivers/Supports*.php'))
        ->map(fn (string $path): string => basename($path, '.php'))
        ->reject(fn (string $contract): bool => $contract === 'SupportsCreateInlineResponses')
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
    expect(Capability::tryFromContract($capability->contract()))->toBe($capability);
})->with(fn (): array => array_map(fn (Capability $capability): array => [$capability], Capability::cases()));

it('resolves no capability from a contract that backs none', function (): void {
    expect(Capability::tryFromContract(Driver::class))->toBeNull();
});
