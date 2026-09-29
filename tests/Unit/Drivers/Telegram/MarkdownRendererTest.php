<?php

declare(strict_types=1);

use Laravel\Converse\Drivers\Telegram\MarkdownRenderer;

it('converts common Markdown to Telegram MarkdownV2', function (): void {
    expect(MarkdownRenderer::render('**Important**: use `php artisan`!'))
        ->toBe('*Important*: use `php artisan`\!');
});

it('escapes Telegram MarkdownV2 control characters in plain text', function (): void {
    expect(MarkdownRenderer::render('Version 1.2 - ready'))
        ->toBe('Version 1\.2 \- ready');
});

it('leaves a link target unescaped while escaping the text around it', function (): void {
    expect(MarkdownRenderer::render('See [the docs](https://example.com/a-b_c) for 1.2'))
        ->toBe('See [the docs](https://example.com/a-b_c) for 1\.2');
});

it('escapes backticks and backslashes inside code', function (): void {
    expect(MarkdownRenderer::render('Run `echo \\` now`'))
        ->toBe('Run `echo \\\\` now\\`');
});

it('cannot be made to duplicate code spans with a forged placeholder', function (): void {
    expect(MarkdownRenderer::render("`code` \x1D0\x1D"))
        ->toBe('`code` 0');
});

it('renders code nested inside bold text and link labels', function (): void {
    expect(MarkdownRenderer::render('**use `code` here** and [a `b`](https://example.com)'))
        ->toBe('*use `code` here* and [a `b`](https://example.com)');
});
