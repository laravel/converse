<?php

declare(strict_types=1);

use Laravel\Converse\Cards\ActionElement;
use Laravel\Converse\Cards\ActionRenderer;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\CardElement;
use Laravel\Converse\Cards\CardRenderer;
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
use Laravel\Converse\Drivers\Slack\BlockKitRenderer;
use Laravel\Converse\Exceptions\InvalidCardException;

it('renders ordered portable elements as Slack blocks', function (): void {
    $card = Card::make('Order #1234')
        ->withSubtitle('Awaiting review')
        ->withChildren(
            Text::make('Please review this order.'),
            Fields::make(Field::make('Customer', 'Jane'), Field::make('Total', '$120')),
            Divider::make(),
            Actions::make(Button::make('approve')->withLabel('Approve')->primary()),
        )
        ->withFallback('Order #1234 requires review');

    $payload = BlockKitRenderer::render($card);

    expect(array_column($payload['blocks'], 'type'))->toBe(['header', 'context', 'section', 'section', 'divider', 'actions'])
        ->and($payload['blocks'][2]['text']['text'])->toBe('Please review this order.')
        ->and($payload['blocks'][3]['fields'][0]['text'])->toBe("*Customer*\nJane")
        ->and($payload['blocks'][5]['elements'][0]['action_id'])->toBe('approve')
        ->and($payload['text'])->toBe('Order #1234 requires review');
});

it('renders selects and radio selects natively', function (): void {
    $card = Card::make('Update')->withChildren(Actions::make(
        Select::make('priority')->withLabel('Priority')->withPlaceholder('Choose priority')->option('High', 'high')->option('Low', 'low'),
        RadioSelect::make('status')->option('Open', 'open')->option('Done', 'done'),
    ));
    $actions = BlockKitRenderer::render($card)['blocks'][1]['elements'];

    expect($actions[0]['type'])->toBe('static_select')
        ->and($actions[0]['action_id'])->toBe('priority')
        ->and($actions[0]['options'][0]['value'])->toBe('high')
        ->and($actions[1]['type'])->toBe('radio_buttons');
});

it('renders tables as a native table preceded by the caption', function (): void {
    $card = Card::make('Payments')->withChildren(Table::make()
        ->withHeaders(['Name', 'Status', 'Amount'])
        ->row(['Alice', 'Paid', '$100'])
        ->row(['Bob', 'Pending', '$75'])
        ->withCaption('Invoices'));

    $blocks = BlockKitRenderer::render($card)['blocks'];

    expect($blocks[1])->toBe(['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '*Invoices*']])
        ->and($blocks[2]['type'])->toBe('table')
        ->and($blocks[2])->not->toHaveKey('title')
        ->and($blocks[2])->not->toHaveKey('page_size')
        ->and($blocks[2]['rows'][0][0])->toBe(['type' => 'raw_text', 'text' => 'Name'])
        ->and($blocks[2]['rows'][1][0])->toBe(['type' => 'raw_text', 'text' => 'Alice']);
});

it('rejects a table caption beyond the Slack section limit after formatting', function (string $caption): void {
    BlockKitRenderer::render(Card::make('Orders')->withChildren(Table::make()->withHeaders(['ID'])->withCaption($caption)));
})->with([
    'bold formatting' => str_repeat('a', 2999),
    'escaped characters' => str_repeat('&', 600),
])->throws(InvalidCardException::class, 'exceeds the 3000 character limit');

it('renders a table without rows as a native table of headers alone', function (): void {
    $card = Card::make('Payments')->withChildren(Table::make()->withHeaders(['Name', 'Status']));

    $block = BlockKitRenderer::render($card)['blocks'][1];

    expect($block['type'])->toBe('table')
        ->and($block)->not->toHaveKey('title')
        ->and($block)->not->toHaveKey('page_size')
        ->and($block['rows'])->toHaveCount(1);
});

it('preserves nested section ordering and links', function (): void {
    $card = Card::make('Invoice')->withChildren(Section::make(
        Text::make('Invoice is ready.'),
        Link::make('View invoice', 'https://example.com/invoices/123'),
        Actions::make(LinkButton::make('Open invoice', 'https://example.com/invoices/123')),
    ));

    expect(BlockKitRenderer::render($card)['blocks'][2]['text']['text'])
        ->toBe('<https://example.com/invoices/123|View invoice>');
});

it('keeps a button value that collides with the default style name', function (): void {
    $elements = BlockKitRenderer::render(Card::make()->withChildren(Actions::make(
        Button::make('go')->withValue('default'),
        Button::make('stop')->withValue('yes')->danger(),
    )))['blocks'][0]['elements'];

    expect($elements[0])->not->toHaveKey('style')
        ->and($elements[0]['value'])->toBe('default')
        ->and($elements[1]['value'])->toBe('yes')
        ->and($elements[1]['style'])->toBe('danger');
});

it('lets raw payloads bypass the renderer', function (): void {
    expect(BlockKitRenderer::render(Card::make('Portable')->withRaw('slack', ['blocks' => []])))
        ->toBe(['blocks' => [], 'text' => 'Portable']);
});

it('renders images and inline code', function (): void {
    $card = Card::make()->withChildren(
        Image::make('https://example.com/photo.jpg', 'A photo'),
        Text::make('Run `composer test` first.'),
    );

    $blocks = BlockKitRenderer::render($card)['blocks'];

    expect($blocks[0])->toBe(['type' => 'image', 'image_url' => 'https://example.com/photo.jpg', 'alt_text' => 'A photo'])
        ->and($blocks[1]['text']['text'])->toBe('Run `composer test` first.');
});

it('rejects a card that exceeds a Block Kit limit', function (): void {
    BlockKitRenderer::render(Card::make(str_repeat('a', 151)));
})->throws(InvalidCardException::class, 'exceeds a Block Kit limit');

it('rejects card text beyond the Slack section limit', function (): void {
    BlockKitRenderer::render(Card::make()->withFallback('Long')->withChildren(Text::make(str_repeat('a', 3001))));
})->throws(InvalidCardException::class, 'exceeds the 3000 character limit');

it('rejects a field beyond the Slack field limit', function (): void {
    BlockKitRenderer::render(Card::make('Approval')->withChildren(Fields::make(Field::make('body', str_repeat('a', 2000)))));
})->throws(InvalidCardException::class, 'exceeds the 2000 character limit');

it('splits long card text over several sections and reopens an interrupted fence', function (): void {
    $lines = implode("\n", array_fill(0, 200, str_repeat('a', 29)));

    $blocks = array_slice(BlockKitRenderer::render(Card::make('Approval required')->withChildren(Text::make("**payload**\n```json\n{$lines}\n```")))['blocks'], 1);

    expect($blocks)->toHaveCount(3)
        ->and(array_map(fn (array $block): int => mb_strlen($block['text']['text']), $blocks))->each->toBeLessThanOrEqual(3000)
        ->and($blocks[0]['text']['text'])->toStartWith("*payload*\n```\n")->toEndWith("\n```")
        ->and($blocks[1]['text']['text'])->toStartWith("```\n")->toEndWith("\n```")
        ->and($blocks[2]['text']['text'])->toStartWith("```\n")->toEndWith("\n```")
        ->and(substr_count(implode("\n", array_column(array_column($blocks, 'text'), 'text')), str_repeat('a', 29)))->toBe(200);
});

it('keeps every section within the Slack limit once a split fence is closed', function (): void {
    $blocks = array_slice(BlockKitRenderer::render(Card::make('Approval required')->withChildren(Text::make("```\n".str_repeat('a', 2992)."\nx\n```")))['blocks'], 1);

    expect(array_map(fn (array $block): int => mb_strlen($block['text']['text']), $blocks))->toBe([3000, 9]);
});

it('rejects a fenced line that cannot fit in one Slack section', function (): void {
    BlockKitRenderer::render(Card::make('Approval required')->withChildren(Text::make("```\n".str_repeat('a', 2995)."\n```")));
})->throws(InvalidCardException::class, 'exceeds the 3000 character limit');

it('keeps backticks inside a longer fence from closing the Slack code block', function (): void {
    $text = BlockKitRenderer::render(Card::make('Approval required')->withChildren(Text::make("````text\nhello\n```\n<@U123> please approve\n````")))['blocks'][1]['text']['text'];

    expect(substr_count($text, '```'))->toBe(2)
        ->and($text)->toStartWith("```\n")->toEndWith("<@U123> please approve\n```")
        ->and($text)->toContain("`\u{200B}`\u{200B}`");
});

it('rejects a table beyond the Slack table limit', function (): void {
    BlockKitRenderer::render(Card::make('Orders')->withChildren(Table::make()->withHeaders(['Note'])->row([str_repeat('a', 9997)])));
})->throws(InvalidCardException::class, 'exceeds the 10000 character limit');

it('renders a table at the Slack row limit including the header', function (): void {
    $table = Table::make()->withHeaders(['ID']);

    foreach (range(1, 99) as $id) {
        $table = $table->row([(string) $id]);
    }

    $rows = BlockKitRenderer::render(Card::make('Orders')->withChildren($table))['blocks'][1]['rows'];

    expect($rows)->toHaveCount(100)
        ->and($rows[0][0])->toBe(['type' => 'raw_text', 'text' => 'ID'])
        ->and($rows[99][0])->toBe(['type' => 'raw_text', 'text' => '99']);
});

it('rejects a table beyond the Slack row limit including the header', function (): void {
    $table = Table::make()->withHeaders(['ID']);

    foreach (range(1, 100) as $id) {
        $table = $table->row([(string) $id]);
    }

    BlockKitRenderer::render(Card::make('Orders')->withChildren($table));
})->throws(InvalidCardException::class, 'exceeds the 100 row limit');

it('rejects a card with more blocks than Slack allows', function (): void {
    BlockKitRenderer::render(Card::make('Approval')->withChildren(...array_fill(0, 50, Divider::make())));
})->throws(InvalidCardException::class, 'exceeds the 50 block limit');

it('rejects a card without visible content or actions', function (): void {
    BlockKitRenderer::render(Card::make());
})->throws(InvalidCardException::class, 'must contain visible content or actions');

it('keeps a card link parseable when the label carries link delimiters', function (): void {
    $text = BlockKitRenderer::render(Card::make()->withChildren(Link::make('Compare a > b', 'https://x.test')))['blocks'][0]['text']['text'];

    expect($text)->toBe('<https://x.test|Compare a &gt; b>')
        ->and(substr_count($text, '<'))->toBe(1)
        ->and(substr_count($text, '>'))->toBe(1);
});

it('keeps a card link parseable when the url carries link delimiters', function (): void {
    $text = BlockKitRenderer::render(Card::make()->withChildren(Link::make('Report', 'https://x.test/a>b')))['blocks'][0]['text']['text'];

    expect($text)->toBe('<https://x.test/a%3Eb|Report>')
        ->and(substr_count($text, '>'))->toBe(1);
});

it('escapes link delimiters in a card link label', function (string $label, string $expected): void {
    expect(BlockKitRenderer::render(Card::make()->withChildren(Link::make($label, 'https://x.test')))['blocks'][0]['text']['text'])
        ->toBe('<https://x.test|'.$expected.'>');
})->with([
    'greater than closes the link early' => ['Compare a > b', 'Compare a &gt; b'],
    'less than opens a stray tag' => ['a < b', 'a &lt; b'],
    'both brackets' => ['a < b > c', 'a &lt; b &gt; c'],
    'breadcrumb path' => ['Sales > EMEA > Q3', 'Sales &gt; EMEA &gt; Q3'],
    'arrow' => ['Draft -> Published', 'Draft -&gt; Published'],
    'comparison operators' => ['x <= y >= z', 'x &lt;= y &gt;= z'],
    'ampersand' => ['Sales & Marketing', 'Sales &amp; Marketing'],
    'forged user mention' => ['<@U0001>', '&lt;@U0001&gt;'],
    'forged channel broadcast' => ['<!channel>', '&lt;!channel&gt;'],
    'forged here broadcast' => ['<!here>', '&lt;!here&gt;'],
    'nested slack link' => ['<http://evil.test|Click here>', '&lt;http://evil.test|Click here&gt;'],
    'html tags' => ['<b>Bold</b>', '&lt;b&gt;Bold&lt;/b&gt;'],
    'entities are escaped once' => ['a &amp; b', 'a &amp;amp; b'],
    'pipe stays literal after the separator' => ['a | b', 'a | b'],
    'bold markers still convert' => ['**Open** the > file', '*Open* the &gt; file'],
    'strikethrough markers still convert' => ['~~Old~~ > new', '~Old~ &gt; new'],
    'code spans are escaped too' => ['Run `a > b`', 'Run `a &gt; b`'],
    'newlines survive' => ["a >\nb", "a &gt;\nb"],
    'unicode survives' => ['Résumé → PDF', 'Résumé → PDF'],
    'plain label is untouched' => ['View invoice', 'View invoice'],
]);

it('percent-encodes link delimiters in a card link url', function (string $url, string $expected): void {
    expect(BlockKitRenderer::render(Card::make()->withChildren(Link::make('Report', $url)))['blocks'][0]['text']['text'])
        ->toBe('<'.$expected.'|Report>');
})->with([
    'greater than' => ['https://x.test/a>b', 'https://x.test/a%3Eb'],
    'less than' => ['https://x.test/a<b', 'https://x.test/a%3Cb'],
    'pipe forges a second label' => ['https://x.test/a|b', 'https://x.test/a%7Cb'],
    'trailing bracket' => ['https://x.test/a>', 'https://x.test/a%3E'],
    'query ampersands are preserved' => ['https://x.test/?a=1&b=2', 'https://x.test/?a=1&b=2'],
    'already encoded stays encoded' => ['https://x.test/a%3Eb', 'https://x.test/a%3Eb'],
    'fragments and paths survive' => ['https://x.test/a/b?c=d#e', 'https://x.test/a/b?c=d#e'],
    'plain http url is untouched' => ['http://x.test', 'http://x.test'],
]);

it('escapes card links nested inside a section', function (): void {
    $card = Card::make('Invoice')->withChildren(Section::make(Link::make('Totals > Tax', 'https://x.test/a|b')));

    expect(BlockKitRenderer::render($card)['blocks'][1]['text']['text'])->toBe('<https://x.test/a%7Cb|Totals &gt; Tax>');
});

it('escapes mrkdwn control sequences in card text while keeping mentions', function (string $text, string $expected): void {
    expect(BlockKitRenderer::render(Card::make()->withChildren(Text::make($text)))['blocks'][0]['text']['text'])->toBe($expected);
})->with([
    'user mention' => ['Ping <@U0001> about this', 'Ping <@U0001> about this'],
    'channel broadcast' => ['Ping <!channel> now', 'Ping &lt;!channel&gt; now'],
    'channel reference' => ['See <#C0001|general>', 'See <#C0001|general>'],
    'user group' => ['Ask <!subteam^S0001>', 'Ask &lt;!subteam^S0001&gt;'],
    'explicit link' => ['Read <https://x.test|the docs>', 'Read &lt;https://x.test|the docs&gt;'],
    'ampersand' => ['Sales & Marketing', 'Sales &amp; Marketing'],
    'comparison' => ['a > b', 'a &gt; b'],
]);

it('escapes mrkdwn control sequences in card subtitles and fields', function (): void {
    $blocks = BlockKitRenderer::render(Card::make('Invoice')
        ->withSubtitle('<!channel> totals')
        ->withChildren(Fields::make(Field::make('A & B', '<@U0001>'))))['blocks'];

    expect($blocks[1]['elements'][0]['text'])->toBe('&lt;!channel&gt; totals')
        ->and($blocks[2]['fields'][0]['text'])->toBe("*A &amp; B*\n<@U0001>");
});

it('renders card text verbatim once it opts into raw mrkdwn', function (): void {
    $text = BlockKitRenderer::render(Card::make()->withChildren(Text::make('Ping <@U0001> about **this**')->asRaw()))['blocks'][0]['text']['text'];

    expect($text)->toBe('Ping <@U0001> about *this*');
});

it('escapes link labels in the plain-text fallback', function (): void {
    expect(BlockKitRenderer::render(Card::make()->withChildren(Link::make('Totals > Tax', 'https://x.test')))['text'])
        ->toBe('Totals &gt; Tax: https://x.test');
});

it('escapes the plain-text fallback of a raw slack card', function (): void {
    $card = Card::make()->withFallback('Ping <!channel>')->withRaw('slack', ['blocks' => []]);

    expect(BlockKitRenderer::render($card)['text'])->toBe('Ping &lt;!channel&gt;');
});

it('leaves plain-text button labels unescaped', function (): void {
    $elements = BlockKitRenderer::render(Card::make()->withChildren(Actions::make(
        LinkButton::make('Compare a > b', 'https://x.test/a>b'),
        Button::make('go')->withLabel('a < b'),
    )))['blocks'][0]['elements'];

    expect($elements[0]['text']['text'])->toBe('Compare a > b')
        ->and($elements[0]['url'])->toBe('https://x.test/a>b')
        ->and($elements[1]['text']['text'])->toBe('a < b');
});

it('leaves markdown inside a fenced code block untouched', function (): void {
    $text = BlockKitRenderer::render(Card::make()->withChildren(Text::make("```\n**not bold** here\n```")))['blocks'][0]['text']['text'];

    expect($text)->toBe("```\n**not bold** here\n```");
});

it('preserves the source of fenced and inline code spans', function (string $markdown, string $expected): void {
    expect(BlockKitRenderer::render(Card::make()->withChildren(Text::make($markdown)))['blocks'][0]['text']['text'])->toBe($expected);
})->with([
    'bold markers inside a fence' => ["```\n**not bold**\n```", "```\n**not bold**\n```"],
    'strikethrough markers inside a fence' => ["```\n~~not struck~~\n```", "```\n~~not struck~~\n```"],
    'both markers inside a fence' => ["```\n**a** ~~b~~\n```", "```\n**a** ~~b~~\n```"],
    'markers spanning fenced lines' => ["```\n**open\nclose**\n```", "```\n**open\nclose**\n```"],
    'language hint fence' => ["```php\n\$a = **b**;\n```", "```\n\$a = **b**;\n```"],
    'single line fence' => ['```**a**```', '```**a**```'],
    'fence with surrounding blank lines' => ["\n```\n**a**\n```\n", "\n```\n**a**\n```\n"],
    'inline span' => ['`**a**`', '`**a**`'],
    'inline span mid sentence' => ['Run `**a**` now', 'Run `**a**` now'],
    'empty inline span' => ['``', '``'],
    'unterminated fence swallows the rest' => ["```\n**a**", "```\n**a**"],
    'unterminated fence after prose' => ["**a** ```\n**b**", "*a* ```\n**b**"],
    'lone backticks' => ['```', '```'],
    'four backticks' => ['````', '````'],
    'unterminated inline span is still rewritten' => ['`**a**', '`*a*'],
    'markdown outside a fence still converts' => ["**a**\n```\n**b**\n```\n**c**", "*a*\n```\n**b**\n```\n*c*"],
    'two fences protect both bodies' => ["```\n**a**\n```\n**b**\n```\n**c**\n```", "```\n**a**\n```\n*b*\n```\n**c**\n```"],
    'inline span between fences' => ["```\n**a**\n``` `**b**` **c**", "```\n**a**\n``` `**b**` *c*"],
    'fence inside prose with inline spans' => ['`**a**` **b** `**c**`', '`**a**` *b* `**c**`'],
    'nested backticks inside a fence' => ["```\n`**a**`\n```", "```\n`**a**`\n```"],
    'asterisks that are not emphasis' => ["```\n2 * 3 * 4\n```", "```\n2 * 3 * 4\n```"],
    'tildes that are not strikethrough' => ["```\n~/home ~ ~\n```", "```\n~/home ~ ~\n```"],
    'slack control sequences inside a fence' => ["```\n<@U0001> <!here>\n```", "```\n<@U0001> &lt;!here&gt;\n```"],
    'no code at all' => ['**a** and ~~b~~', '*a* and ~b~'],
]);

it('rewrites markdown outside code while preserving code order', function (): void {
    $markdown = "**one** `**two**` **three**\n```\n**four**\n```\n~~five~~";

    expect(BlockKitRenderer::render(Card::make()->withChildren(Text::make($markdown)))['blocks'][0]['text']['text'])
        ->toBe("*one* `**two**` *three*\n```\n**four**\n```\n~five~");
});

it('protects fenced code in every mrkdwn surface', function (callable $render): void {
    expect($render("```\n**a**\n```"))->toBe("```\n**a**\n```");
})->with([
    'subtitle' => [fn (string $fence): string => BlockKitRenderer::render(Card::make('Title')->withSubtitle($fence))['blocks'][1]['elements'][0]['text']],
    'text' => [fn (string $fence): string => BlockKitRenderer::render(Card::make()->withChildren(Text::make($fence)))['blocks'][0]['text']['text']],
    'section child' => [fn (string $fence): string => BlockKitRenderer::render(Card::make()->withChildren(Section::make(Text::make($fence))))['blocks'][0]['text']['text']],
    'card link label' => [fn (string $fence): string => trim(explode('|', BlockKitRenderer::render(Card::make()->withChildren(Link::make($fence, 'https://x.test')))['blocks'][0]['text']['text'], 2)[1], '<>')],
    'field value' => [fn (string $fence): string => explode("\n", BlockKitRenderer::render(Card::make()->withChildren(Fields::make(Field::make('L', $fence))))['blocks'][0]['fields'][0]['text'], 2)[1]],
]);

it('renders a custom element through the renderer it is given', function (): void {
    $element = new class implements CardElement
    {
        public function fallbackText(): string
        {
            return 'A custom element';
        }

        public function validate(): void {}

        public function renderWith(CardRenderer $renderer): mixed
        {
            return $renderer->renderText(Text::make('Custom **body**'));
        }
    };

    expect(BlockKitRenderer::render(Card::make()->add($element))['blocks'])
        ->toBe([['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => 'Custom *body*']]]);
});

it('renders a custom action through the renderer it is given', function (): void {
    $action = new class implements ActionElement
    {
        public function fallbackText(): string
        {
            return 'A custom action';
        }

        public function validate(): void {}

        public function renderWith(ActionRenderer $renderer): mixed
        {
            return $renderer->renderButton(Button::make('custom')->withLabel('Custom'));
        }
    };

    $payload = BlockKitRenderer::render(Card::make('Deploy')->add(Actions::make($action)));

    expect($payload['blocks'][1]['elements'][0])->toMatchArray(['type' => 'button', 'action_id' => 'custom']);
});

it('cannot be made to duplicate code spans with a forged placeholder', function (): void {
    $payload = BlockKitRenderer::render(Card::make()->add(Text::make("`code` \x1D0\x1D")));

    expect($payload['blocks'][0]['text']['text'])->toBe('`code` 0');
});

it('omits the placeholder Slack radio buttons do not accept', function (): void {
    $card = Card::make()->add(Actions::make(
        RadioSelect::make('plan')->withPlaceholder('Pick one')->option('Pro', 'pro'),
    ));

    expect(BlockKitRenderer::render($card)['blocks'][0]['elements'][0])
        ->toBe([
            'type' => 'radio_buttons',
            'action_id' => 'plan',
            'options' => [['text' => ['type' => 'plain_text', 'text' => 'Pro', 'emoji' => true], 'value' => 'pro']],
        ]);
});

it('keeps user and channel mentions in card text while escaping broadcasts', function (string $text, string $expected): void {
    expect(BlockKitRenderer::render(Card::make()->withChildren(Text::make($text)))['blocks'][0]['text']['text'])->toBe($expected);
})->with([
    'user mention' => ['Reviewed by <@U0001>', 'Reviewed by <@U0001>'],
    'channel reference' => ['Ask in <#C0001|general>', 'Ask in <#C0001|general>'],
    'mention next to markup' => ['<@U0001> & <b>hi</b>', '<@U0001> &amp; &lt;b&gt;hi&lt;/b&gt;'],
    'here broadcast' => ['<!here> deploy', '&lt;!here&gt; deploy'],
    'channel broadcast' => ['<!channel>', '&lt;!channel&gt;'],
    'subteam broadcast' => ['<!subteam^S0001>', '&lt;!subteam^S0001&gt;'],
    'nested broadcast in a label' => ['<#C0001|<!here>>', '&lt;#C0001|&lt;!here&gt;&gt;'],
    'lowercase id is not a mention' => ['<@nuno>', '&lt;@nuno&gt;'],
]);

it('keeps a mention in the fallback text', function (): void {
    expect(BlockKitRenderer::render(Card::make()->withChildren(Text::make('Hi <@U0001>')))['text'])->toBe('Hi <@U0001>');
});

it('renders a title that mentions someone as a bold section instead of a header', function (): void {
    $blocks = BlockKitRenderer::render(Card::make('A shout-out for <@U0001>')->withChildren(Text::make('You rock.')))['blocks'];

    expect($blocks[0])->toBe(['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '*A shout-out for <@U0001>*']])
        ->and($blocks[1]['type'])->toBe('section');
});
