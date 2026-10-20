<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Divider;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Image;
use Laravel\Converse\Cards\Link;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\RadioSelect;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Table;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Drivers\Telegram\KeyboardRenderer;
use Laravel\Converse\Drivers\Telegram\RichMessageRenderer;
use Laravel\Converse\Exceptions\InvalidCardException;

it('falls selects back to normalized callbacks', function (): void {
    $card = Card::make('Priority')->withChildren(Actions::make(
        Select::make('priority')->option('High', 'high')->option('Low', 'low'),
    ));
    $keyboard = KeyboardRenderer::render($card)['reply_markup']['inline_keyboard'];

    expect($keyboard)->toBe([
        [['text' => 'High', 'callback_data' => 'priority|high']],
        [['text' => 'Low', 'callback_data' => 'priority|low']],
    ]);
});

it('sends button styles', function (): void {
    $card = Card::make('Approval required')->withChildren(Actions::make(
        Button::make('approve')->withLabel('Approve')->primary(),
        Button::make('reject')->withLabel('Reject')->danger(),
        Button::make('later')->withLabel('Later'),
    ));

    expect(KeyboardRenderer::render($card)['reply_markup']['inline_keyboard'][0])->toBe([
        ['text' => 'Approve', 'callback_data' => 'approve', 'style' => 'success'],
        ['text' => 'Reject', 'callback_data' => 'reject', 'style' => 'danger'],
        ['text' => 'Later', 'callback_data' => 'later'],
    ]);
});

it('puts the buttons of an action row side by side', function (): void {
    $card = Card::make('Approval required')->withChildren(Actions::make(
        Button::make('approve')->withLabel('Approve'),
        LinkButton::make('Docs', 'https://laravel.com/docs'),
        Select::make('priority')->option('High', 'high'),
        Button::make('later')->withLabel('Later'),
    ));

    expect(KeyboardRenderer::render($card)['reply_markup']['inline_keyboard'])->toBe([
        [['text' => 'Approve', 'callback_data' => 'approve'], ['text' => 'Docs', 'url' => 'https://laravel.com/docs']],
        [['text' => 'High', 'callback_data' => 'priority|high']],
        [['text' => 'Later', 'callback_data' => 'later']],
    ]);
});

it('wraps an action row after eight buttons', function (): void {
    $card = Card::make('Pick')->withChildren(Actions::make(
        ...array_map(fn (int $i): Button => Button::make("b{$i}")->withLabel("B{$i}"), range(1, 10)),
    ));

    expect(array_map(count(...), KeyboardRenderer::render($card)['reply_markup']['inline_keyboard']))->toBe([8, 2]);
});

it('renders fenced code as a preformatted block', function (): void {
    $card = Card::make()->withChildren(Text::make("**items**\n```json\n[\"<b>\"]\n```"));

    expect(KeyboardRenderer::render($card)['text'])->toBe("<b>items</b>\n<pre><code class=\"language-json\">[&quot;&lt;b&gt;&quot;]</code></pre>")
        ->and(RichMessageRenderer::render($card)['rich_message']['html'])->toBe('<p><b>items</b></p><pre><code class="language-json">[&quot;&lt;b&gt;&quot;]</code></pre>');
});

it('recognizes fenced code with Windows line endings', function (): void {
    $card = Card::make()->withChildren(Text::make("Before\r\n```json\r\n{}\r\n```\r\nAfter"));

    expect(RichMessageRenderer::render($card)['rich_message']['html'])->toBe('<p>Before</p><pre><code class="language-json">{}</code></pre><p>After</p>');
});

it('keeps prose around fenced code in rich message paragraphs', function (): void {
    $card = Card::make()->withChildren(Text::make("Before\n```\nx = 1\n```\nAfter"));

    expect(RichMessageRenderer::render($card)['rich_message']['html'])->toBe('<p>Before</p><pre><code>x = 1</code></pre><p>After</p>');
});

it('renders tables as HTML in rich messages', function (): void {
    $card = Card::make('Payments')->withChildren(Table::make()
        ->withHeaders(['Name', 'Status', 'Amount'])
        ->row(['Alice', 'Paid', '$100'])
        ->row(['Bob', 'Pending', '$75'])
        ->withCaption('Invoices'));

    expect(RichMessageRenderer::render($card)['rich_message']['html'])
        ->toContain('<table bordered>', '<th>Name</th>', '<td>Alice</td>');
});

it('preserves nested section ordering and links', function (): void {
    $card = Card::make('Invoice')->withChildren(Section::make(
        Text::make('Invoice is ready.'),
        Link::make('View invoice', 'https://example.com/invoices/123'),
        Actions::make(LinkButton::make('Open invoice', 'https://example.com/invoices/123')),
    ));

    expect(KeyboardRenderer::render($card)['text'])
        ->toContain('<a href="https://example.com/invoices/123">View invoice</a>');
});

it('renders image elements in rich cards', function (): void {
    $card = Card::make()->withChildren(Image::make('https://example.com/photo.jpg', 'A photo'));

    expect(RichMessageRenderer::render($card)['rich_message']['html'])
        ->toBe('<figure><img src="https://example.com/photo.jpg"/><figcaption>A photo</figcaption></figure>');
});

it('lets raw payloads bypass the renderer', function (): void {
    expect(KeyboardRenderer::render(Card::make('Portable')->withRaw('telegram', ['text' => 'Native'])))
        ->toBe(['text' => 'Native']);
});

it('renders subtitles, dividers, fields, and tables as plain text', function (): void {
    $card = Card::make('Invoice')
        ->withSubtitle('Awaiting review')
        ->withChildren(
            Divider::make(),
            Fields::make(Field::make('Customer', 'Jane')),
            Table::make()->withHeaders(['Name'])->row(['Alice']),
        );

    expect(KeyboardRenderer::render($card)['text'])
        ->toContain('<i>Awaiting review</i>', '———', "<b>Customer</b>\nJane", '<pre>');
});

it('falls back to the card fallback text when only actions render', function (): void {
    $card = Card::make()->withFallback('Nothing to show')->withChildren(Actions::make(Button::make('go')->withLabel('Go')));

    expect(KeyboardRenderer::render($card)['text'])->toBe('Nothing to show');
});

it('rejects card text beyond the Telegram length limit', function (): void {
    KeyboardRenderer::render(Card::make()->withChildren(Text::make(str_repeat('a', 4097))));
})->throws(InvalidCardException::class, 'between 1 and 4096 characters');

it('renders a rich message beyond the plain text limit', function (): void {
    $html = RichMessageRenderer::render(Card::make()->withChildren(Text::make(str_repeat('a', 5000))))['rich_message']['html'];

    expect($html)->toBe('<p>'.str_repeat('a', 5000).'</p>');
});

it('rejects a rich message beyond the Telegram rich text limit', function (): void {
    RichMessageRenderer::render(Card::make()->withChildren(Text::make(str_repeat('a', 32769))));
})->throws(InvalidCardException::class, 'exceeds the 32768 character limit');

it('rejects a rich message with more blocks than Telegram allows', function (): void {
    RichMessageRenderer::render(Card::make('Approval required')->withChildren(...array_fill(0, 500, Divider::make())));
})->throws(InvalidCardException::class, 'exceeds the 500 block limit');

it('does not count table rows as rich message blocks', function (): void {
    $table = Table::make()->withHeaders(['Order']);

    foreach (range(1, 100) as $row) {
        $table = $table->row(["DEMO-{$row}"]);
    }

    $html = RichMessageRenderer::render(Card::make('Orders')->withChildren(...array_fill(0, 5, $table), ...array_fill(0, 490, Divider::make())))['rich_message']['html'];

    expect(substr_count($html, '<tr>'))->toBe(505);
});

it('rejects callback data beyond the Telegram byte limit', function (): void {
    KeyboardRenderer::render(Card::make('Priority')->withChildren(Actions::make(
        Select::make(str_repeat('p', 60))->option('High', 'high'),
    )));
})->throws(InvalidCardException::class, 'exceeds the 64 byte callback data limit');

it('rejects an action ID containing the callback separator', function (): void {
    KeyboardRenderer::render(Card::make('Priority')->withChildren(Actions::make(Button::make('approve|now')->withLabel('Approve'))));
})->throws(InvalidCardException::class, 'may not contain [|]');

it('protects code spans from inline emphasis', function (string $text, string $expected): void {
    expect(KeyboardRenderer::render(Card::make()->withChildren(Text::make($text)))['text'])->toBe($expected);
})->with([
    'bold markers inside code' => ['Run `git commit **-m**` now', 'Run <code>git commit **-m**</code> now'],
    'italic markers inside code' => ['Use `a _b_ c` please', 'Use <code>a _b_ c</code> please'],
    'strikethrough markers inside code' => ['Try `a ~~b~~ c` first', 'Try <code>a ~~b~~ c</code> first'],
    'dunder identifiers inside code' => ['Override `__init__` here', 'Override <code>__init__</code> here'],
    'emphasis outside code still renders' => ['**Deploy** the `main` branch', '<b>Deploy</b> the <code>main</code> branch'],
    'every code span is protected' => ['`a **x**` then `b _y_`', '<code>a **x**</code> then <code>b _y_</code>'],
    'code spans nest inside emphasis' => ['**Run `x` now**', '<b>Run <code>x</code> now</b>'],
    'code adjacent to emphasis' => ['`a`_b_', '<code>a</code><i>b</i>'],
    'html inside code is escaped' => ['`<b>hi</b>`', '<code>&lt;b&gt;hi&lt;/b&gt;</code>'],
    'ampersands inside code are escaped' => ['`a && b`', '<code>a &amp;&amp; b</code>'],
    'quotes inside code are escaped' => ['`say "hi"`', '<code>say &quot;hi&quot;</code>'],
    'html outside code is escaped' => ['5 < 6 & 7 > 2', '5 &lt; 6 &amp; 7 &gt; 2'],
    'all three emphases render' => ['**b** ~~s~~ _i_', '<b>b</b> <s>s</s> <i>i</i>'],
    'emphasis spans newlines' => ["**a\nb**", "<b>a\nb</b>"],
    'unterminated backticks stay literal' => ['a ` b', 'a ` b'],
    'backticks across newlines are not code' => ["a `b\nc` d", "a `b\nc` d"],
    'underscores inside words are not italics' => ['snake_case_name', 'snake_case_name'],
    'plain text passes through' => ['Nothing to format', 'Nothing to format'],
]);

it('protects code spans in rich messages', function (): void {
    $card = Card::make()->withChildren(Text::make('Run `a **b**` now'));

    expect(RichMessageRenderer::render($card)['rich_message']['html'])->toBe('<p>Run <code>a **b**</code> now</p>');
});

it('protects code spans in field values', function (): void {
    $card = Card::make()->withChildren(Fields::make(Field::make('Command', 'Run `git **push**`')));

    expect(KeyboardRenderer::render($card)['text'])->toBe("<b>Command</b>\nRun <code>git **push**</code>");
});

it('keeps a card element whose text is the string zero', function (): void {
    $card = Card::make()->withChildren(Text::make('0'), Text::make('Deployed'));

    expect(KeyboardRenderer::render($card)['text'])->toBe("0\n\nDeployed");
});

it('keeps a section element whose text is the string zero', function (): void {
    $card = Card::make()->withChildren(Section::make(Text::make('0'), Text::make('Deployed')));

    expect(KeyboardRenderer::render($card)['text'])->toBe("0\n\nDeployed");
});

it('cannot be made to duplicate code spans with a forged placeholder', function (): void {
    $card = Card::make()->withChildren(Text::make("`code` \x1D0\x1D"));

    expect(KeyboardRenderer::render($card)['text'])->toBe('<code>code</code> 0');
});

it('renders the subtitle and dividers as rich message tags', function (): void {
    $card = Card::make('Deploy')->withSubtitle('Production')->withChildren(Divider::make());

    expect(RichMessageRenderer::render($card)['rich_message']['html'])->toBe('<h1>Deploy</h1><footer>Production</footer><hr/>');
});

it('renders an image as its alt text and radio options as callbacks in plain messages', function (): void {
    $card = Card::make()->withChildren(
        Image::make('https://example.com/photo.jpg', 'A photo'),
        Actions::make(RadioSelect::make('size')->option('Large', 'lg')),
    );

    expect(KeyboardRenderer::render($card))->toMatchArray([
        'text' => 'A photo',
        'reply_markup' => ['inline_keyboard' => [[['text' => 'Large', 'callback_data' => 'size|lg']]]],
    ]);
});
