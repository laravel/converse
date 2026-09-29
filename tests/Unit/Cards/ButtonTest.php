<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Button;
use Laravel\Converse\Exceptions\InvalidCardException;

it('rejects an empty action ID', function (): void {
    Button::make('');
})->throws(InvalidCardException::class, 'must not be empty');

it('rejects an empty label', function (): void {
    Button::make('approve')->withLabel('')->validate();
})->throws(InvalidCardException::class, 'label must not be empty');

it('rejects a URL that is not absolute HTTP', function (): void {
    Button::make('open')->withLabel('Open')->withUrl('ftp://example.com');
})->throws(InvalidCardException::class, 'must start with [http://] or [https://]');

it('rejects a callback URL that is not absolute HTTPS', function (): void {
    Button::make('approve')->withLabel('Approve')->withCallbackUrl('example.com/hook');
})->throws(InvalidCardException::class, 'callback URL must be an absolute HTTPS URL');

it('rejects a plaintext callback URL the delivery leg would refuse', function (): void {
    Button::make('approve')->withLabel('Approve')->withCallbackUrl('http://hooks.example.com/hook');
})->throws(InvalidCardException::class, 'callback URL must be an absolute HTTPS URL');

it('rejects a button that both opens a URL and delivers a callback', function (): void {
    Button::make('approve')->withLabel('Approve')->withUrl('https://example.com')->withCallbackUrl('https://example.com/hook');
})->throws(InvalidCardException::class, 'cannot open a URL and deliver an action callback');

it('rejects an unsupported style', function (): void {
    new class('approve') extends Button
    {
        protected string $style = 'warning';
    };
})->throws(InvalidCardException::class, 'Unsupported portable card action style [warning]');

it('uses the button label as fallback text', function (): void {
    expect(Button::make('approve')->withLabel('Approve')->fallbackText())->toBe('Approve');
});

it('derives a new button instead of rewriting the one it was given', function (): void {
    $button = Button::make('approve');

    $derived = $button->withLabel('Approve')->withValue('1042')->once()->primary();

    expect($button->label())->toBe('approve')
        ->and($button->value())->toBeNull()
        ->and($button->isOnce())->toBeFalse()
        ->and($button->style())->toBe('default')
        ->and($derived)->not->toBe($button)
        ->and($derived->label())->toBe('Approve')
        ->and($derived->value())->toBe('1042')
        ->and($derived->isOnce())->toBeTrue()
        ->and($derived->style())->toBe('primary');
});
