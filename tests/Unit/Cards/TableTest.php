<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Table;
use Laravel\Converse\Exceptions\InvalidCardException;

it('rejects rows that do not match the header column count', function (): void {
    Table::make()->withHeaders(['A', 'B'])->row(['only one'])->validate();
})->throws(InvalidCardException::class, 'column count');

it('rejects a table without headers', function (): void {
    Table::make()->row(['only one'])->validate();
})->throws(InvalidCardException::class, 'between 1 and 20 non-empty headers');

it('rejects a table with an empty header', function (): void {
    Table::make()->withHeaders(['A', ''])->validate();
})->throws(InvalidCardException::class, 'between 1 and 20 non-empty headers');

it('rejects an empty caption', function (): void {
    Table::make()->withHeaders(['A'])->withCaption('')->validate();
})->throws(InvalidCardException::class, 'captions must not be empty');

it('derives a new table instead of rewriting the one it was given', function (): void {
    $table = Table::make()->withHeaders(['Plan', 'Seats']);

    $derived = $table->row(['Pro', '12'])->withCaption('Active plans');

    expect($table->rows())->toBeEmpty()
        ->and($table->caption())->toBeNull()
        ->and($derived)->not->toBe($table)
        ->and($derived->rows()->all())->toBe([['Pro', '12']])
        ->and($derived->caption())->toBe('Active plans');
});

it('builds fallback text without folding the headers into the rows', function (): void {
    $table = Table::make()->withHeaders(['Plan', 'Seats'])->row(['Pro', '12']);

    $first = $table->fallbackText();

    expect($first)->toBe("Plan | Seats\nPro | 12")
        ->and($table->fallbackText())->toBe($first)
        ->and($table->rows()->all())->toBe([['Pro', '12']]);
});

it('hands out a fresh row collection that callers cannot write back into', function (): void {
    $table = Table::make()->withHeaders(['Plan'])->row(['Pro']);

    $table->rows()->prepend(['Free'])->push(['Enterprise']);

    expect($table->rows()->all())->toBe([['Pro']]);
});
