<?php

declare(strict_types=1);

use Laravel\Converse\Drivers\WhatsApp\MarkdownRenderer;

it('converts common Markdown to WhatsApp formatting', function (): void {
    expect(MarkdownRenderer::render('**Important**: use `php artisan` and ~~old~~ _new_'))
        ->toBe('*Important*: use `php artisan` and ~old~ _new_');
});

it('renders ATX headings as WhatsApp bold lines', function (): void {
    expect(MarkdownRenderer::render("### Core Mechanism\n\n**Initial Load:** done"))
        ->toBe("*Core Mechanism*\n\n*Initial Load:* done");
});

it('renders links as label plus URL', function (): void {
    expect(MarkdownRenderer::render('See [the docs](https://example.com/a-b_c) now'))
        ->toBe('See the docs (https://example.com/a-b_c) now');
});

it('renders fenced code blocks without a language tag', function (): void {
    expect(MarkdownRenderer::render("Run:\n```php\necho 1;\n```"))
        ->toBe("Run:\n```\necho 1;\n```");
});

it('cannot be made to duplicate code spans with a forged placeholder', function (): void {
    expect(MarkdownRenderer::render("`code` \x1D0\x1D"))
        ->toBe('`code` 0');
});

it('renders code nested inside bold text', function (): void {
    expect(MarkdownRenderer::render('**use `code` here**'))
        ->toBe('*use `code` here*');
});
