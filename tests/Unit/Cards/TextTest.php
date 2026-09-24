<?php

declare(strict_types=1);

use Laravel\Converse\Cards\CardLink;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Exceptions\InvalidCardException;

it('rejects empty card text', function (): void {
    Text::make('');
})->throws(InvalidCardException::class, 'card text must not be empty');

it('rejects a card link without a label', function (): void {
    CardLink::make('', 'https://example.com');
})->throws(InvalidCardException::class, 'requires a label and an absolute HTTP URL');

it('rejects a card link URL that is not absolute HTTP', function (): void {
    CardLink::make('Invoice', 'example.com/invoices/1');
})->throws(InvalidCardException::class, 'requires a label and an absolute HTTP URL');

it('derives a new text block instead of rewriting the one it was given', function (): void {
    $text = Text::make('**Order #1042**');

    $derived = $text->asRaw();

    expect($text->isRaw())->toBeFalse()
        ->and($derived)->not->toBe($text)
        ->and($derived->isRaw())->toBeTrue();
});
