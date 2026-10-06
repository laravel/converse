<?php

declare(strict_types=1);

use Laravel\Converse\Drivers\Terminal\MarkdownRenderer;
use Laravel\Converse\Drivers\Terminal\TerminalRenderer;
use Laravel\Converse\Markdown;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Helper;

use function Termwind\parse;

function terminal(string $markdown, int $width = 40): string
{
    $text = Helper::removeDecoration(new OutputFormatter, parse('<div>'.MarkdownRenderer::render($markdown, $width).'</div>'));

    return collect(explode("\n", $text))->map(fn (string $line): string => rtrim(str_replace("\u{a0}", ' ', substr($line, 2))))->implode("\n");
}

it('styles inline markdown', function (): void {
    $html = MarkdownRenderer::render('**bold** *italic* ~~gone~~ `code`', 40);

    expect($html)
        ->toContain('<span class="font-bold">bold</span>')
        ->toContain('<span class="italic">italic</span>')
        ->toContain('<span class="line-through">gone</span>')
        ->toContain('<span class="text-yellow">code</span>')
        ->and(terminal('**bold** text'))->toContain('bold text')->not->toContain('**');
});

it('wraps paragraphs at the width without splitting styled words', function (): void {
    expect(terminal('one two three **four five** six', 14))
        ->toContain("one two three\n", 'four five six');
});

it('splits a word longer than the width', function (): void {
    expect(terminal(str_repeat('a', 12), 5))->toContain("aaaaa\n", "aaaaa\n", 'aa')
        ->and(terminal(str_repeat('日', 5), 4))->toContain("日日\n", "日日\n", '日');
});

it('keeps every line break the way chat platforms do', function (): void {
    expect(terminal("first  \nsecond\nthird"))->toContain("first\nsecond\nthird");
});

it('renders headings in bold', function (): void {
    expect(MarkdownRenderer::render('## Setup', 40))->toContain('<span class="font-bold">Setup</span>')
        ->and(terminal('## Learn C#'))->toContain('Learn C#')
        ->and(terminal('## Closed ##'))->toContain('Closed')->not->toContain('#');
});

it('renders bullet, ordered, nested, and task lists with hanging indents', function (): void {
    expect(terminal("- first item that wraps under the bullet\n- [x] done\n  1. nested\n  2. again", 20))
        ->toContain('• first item that', '  wraps under the', '• ☑ done', '  1. nested', '  2. again')
        ->and(terminal("9. nine\n10. ten"))->toContain('9. nine', '10. ten');
});

it('separates the items of a loose list', function (): void {
    expect(terminal("- one\n\n- two"))->toContain("• one\n\n• two");
});

it('renders fenced code without reflowing it', function (): void {
    expect(terminal("```php\n\$a  = 1;\n\nreturn \$a;\n```\nafter"))
        ->toContain('php', '│ $a  = 1;', '│ return $a;', 'after')
        ->and(terminal("~~~\nplain\n~~~"))->toContain('│ plain')->not->toContain('~~~');
});

it('renders block quotes, rules, html, links, and images', function (): void {
    expect(terminal("> quoted\n\n---\n\n<div>raw</div>\n\nSee [docs](https://laravel.com) or <https://laravel.com>.\n\n![logo](logo.png)"))
        ->toContain('│ quoted', str_repeat('─', 40), '<div>raw</div>', 'See docs (https://laravel.com) or', 'https://laravel.com.', '[logo]');
});

it('renders tables with aligned columns', function (): void {
    expect(terminal("| Driver | Status |\n| --- | --- |\n| Slack | stable |\n| Telegram | beta |"))
        ->toContain('Driver     Status', '────────   ──────', 'Slack      stable', 'Telegram   beta');
});

it('renders markdown content and markdown card text, and leaves strings alone', function (): void {
    expect(TerminalRenderer::render(Markdown::make('**hi**'), 40))->toContain('<span class="font-bold">hi</span>')
        ->and(TerminalRenderer::render('**hi**', 40))->toContain('**hi**');
});

it('makes links clickable in terminals that support hyperlinks', function (): void {
    expect(MarkdownRenderer::render('[docs](https://laravel.com) and <https://laravel.com>', 60))
        ->toContain('<a class="underline" href="https://laravel.com">docs</a>')
        ->toContain('<a class="text-gray" href="https://laravel.com">(https://laravel.com)</a>')
        ->toContain('<a class="underline" href="https://laravel.com">https://laravel.com</a>');
});

it('keeps an indented continuation line with its list item', function (): void {
    expect(terminal("- first\n  continued\nafter"))->toContain("• first\n  continued\nafter");
});
