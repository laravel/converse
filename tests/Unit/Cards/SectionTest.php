<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Divider;
use Laravel\Converse\Cards\Link;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Exceptions\InvalidCardException;

it('joins the fallback text of its visible children', function (): void {
    $section = Section::make(Text::make('Please review this order.'), Divider::make())
        ->add(Link::make('Invoice', 'https://example.com/invoices/1'));

    expect($section->fallbackText())->toBe("Please review this order.\nInvoice: https://example.com/invoices/1");
});

it('validates the children added after construction', function (): void {
    Section::make()->add(Text::make('Fine'))->add(new Text(''))->validate();
})->throws(InvalidCardException::class, 'card text must not be empty');

it('derives a new section instead of rewriting the one it was given', function (): void {
    $section = Section::make(Text::make('Please review this order.'));

    $derived = $section->add(Divider::make());

    expect($section->children())->toHaveCount(1)
        ->and($derived)->not->toBe($section)
        ->and($derived->children())->toHaveCount(2);
});

it('hands out a fresh child collection that callers cannot write back into', function (): void {
    $section = Section::make(Text::make('Please review this order.'));

    $section->children()->push(Divider::make());

    expect($section->children())->toHaveCount(1);
});
