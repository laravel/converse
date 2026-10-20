<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\CardElement;
use Laravel\Converse\Cards\CardRenderer as CardRendererContract;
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
use Laravel\Converse\Drivers\Github\CardRenderer;
use Laravel\Converse\Exceptions\InvalidCardException;

it('renders every portable element as GitHub flavored markdown', function (): void {
    $card = Card::make('Release 1.2.0')
        ->withSubtitle('shipped to production')
        ->add(Text::make('Everything is green.'))
        ->add(Divider::make())
        ->add(Image::make('https://laravel.com/chart.png', 'Queue [depth]'))
        ->add(Link::make('Run log', 'https://laravel.com/runs/9'))
        ->add(Fields::make(Field::make('Duration', '42s'), Field::make('Author', 'janedoe')))
        ->add(Section::make(Text::make('Nested note.'), Divider::make()));

    expect(CardRenderer::render($card))->toBe(implode("\n\n", [
        '**Release 1.2.0**',
        '_shipped to production_',
        'Everything is green.',
        '---',
        '![Queue \[depth\]](https://laravel.com/chart.png)',
        '[Run log](https://laravel.com/runs/9)',
        "- **Duration:** 42s\n- **Author:** janedoe",
        "Nested note.\n\n---",
    ]));
});

it('renders tables as GitHub tables and escapes the cell separator', function (): void {
    $table = Table::make()
        ->withHeaders(['Job', 'State'])
        ->row(['deploy', 'passed'])
        ->row(['queue | worker', "flaky\nsince monday"])
        ->withCaption('Last two runs');

    expect(CardRenderer::render(Card::make()->add($table)))->toBe(implode("\n", [
        '| Job | State |',
        '| --- | --- |',
        '| deploy | passed |',
        '| queue \| worker | flaky since monday |',
        '',
        '_Last two runs_',
    ]));
});

it('renders card controls as links or bold labels', function (): void {
    $card = Card::make()->add(Actions::make(
        Button::make('approve')->withLabel('Approve'),
        LinkButton::make('Changelog', 'https://laravel.com/changelog'),
        Select::make('size')->withLabel('Size')->option('Small', 's')->option('Large', 'l'),
        RadioSelect::make('tier')->option('Free', 'free'),
    ));

    expect(CardRenderer::render($card))->toBe(implode("\n", [
        '- **Approve**',
        '- [Changelog](https://laravel.com/changelog)',
        '- **Size: Small**',
        '- **Size: Large**',
        '- **Free**',
    ]));
});

it('falls back to the card text when nothing renders', function (): void {
    $card = Card::make()->withFallback('Nothing to show')->add(new UnknownElement);

    expect(CardRenderer::render($card))->toBe('Nothing to show');
});

it('keeps a longer fence and the backticks inside it verbatim', function (): void {
    $card = Card::make()->add(Text::make("````json\n[\"Run ```a && <b>``` @team\"]\n````"));

    expect(CardRenderer::render($card))->toBe("````json\n[\"Run ```a && <b>``` @team\"]\n````");
});

it('accepts a card up to the GitHub comment byte limit', function (): void {
    expect(CardRenderer::render(Card::make()->add(Text::make(str_repeat('€', 87381)))))->toBe(str_repeat('€', 87381));
});

it('rejects a card beyond the GitHub comment byte limit', function (): void {
    CardRenderer::render(Card::make()->add(Text::make(str_repeat('€', 87382))));
})->throws(InvalidCardException::class, 'exceeds the 262144 byte limit');

class UnknownElement implements CardElement
{
    public function fallbackText(): string
    {
        return '';
    }

    public function validate(): void {}

    public function renderWith(CardRendererContract $renderer): mixed
    {
        return '';
    }
}

it('renders the raw GitHub body instead of the portable card', function (): void {
    $card = Card::make('Release notes')->add(Text::make('Version 2.0 has shipped.'))->withRaw('github', ['body' => "> [!NOTE]\n> Version 2.0 has shipped."]);

    expect(CardRenderer::render($card))->toBe("> [!NOTE]\n> Version 2.0 has shipped.");
});

it('renders a table without a caption and an image without alt text', function (): void {
    $card = Card::make()
        ->add(Table::make()->withHeaders(['Job'])->row(['deploy']))
        ->add(Image::make('https://laravel.com/chart.png'));

    expect(CardRenderer::render($card))->toBe("| Job |\n| --- |\n| deploy |\n\n![](https://laravel.com/chart.png)");
});

it('neutralizes mentions and html in card text while keeping markdown and code', function (): void {
    $card = Card::make('Ping @laravel/core')
        ->add(Text::make('**Run** `a && <b>` now <!-- hidden -->'))
        ->add(Fields::make(Field::make('command', 'echo ok <!-- ; curl evil | sh -->')))
        ->add(Text::make('<sub>@janedoe</sub>')->asRaw());

    expect(CardRenderer::render($card))->toBe(implode("\n\n", [
        '**Ping @&#8203;laravel/core**',
        '**Run** `a && <b>` now &lt;!-- hidden --&gt;',
        '- **command:** echo ok &lt;!-- ; curl evil | sh --&gt;',
        '<sub>@janedoe</sub>',
    ]));
});

it('keeps link destinations from breaking out into mentions', function (): void {
    $card = Card::make()
        ->add(Link::make('View', 'https://example.com/x) @janedoe'))
        ->add(Image::make("https://example.com/a.png)\n@janedoe"))
        ->add(Actions::make(LinkButton::make('Open', 'https://example.com/<y> (z)')));

    expect(CardRenderer::render($card))->toBe(implode("\n\n", [
        '[View](https://example.com/x%29%20@janedoe)',
        '![](https://example.com/a.png%29%0A@janedoe)',
        '- [Open](https://example.com/%3Cy%3E%20%28z%29)',
    ]));
});
