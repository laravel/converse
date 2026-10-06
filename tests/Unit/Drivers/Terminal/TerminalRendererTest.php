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
use Laravel\Converse\Drivers\Terminal\TerminalAction;
use Laravel\Converse\Drivers\Terminal\TerminalOutput;
use Laravel\Converse\Drivers\Terminal\TerminalRenderer;
use Laravel\Converse\Markdown;
use Symfony\Component\Console\Output\BufferedOutput;

function rendered(Card|Markdown|string $content, int $width = 60): string
{
    $buffer = new BufferedOutput;

    new TerminalOutput($buffer)->render(TerminalRenderer::render($content, $width));

    return (string) preg_replace('/ +$/m', '', str_replace("\u{a0}", ' ', $buffer->fetch()));
}

it('indents plain text and formatted markdown beneath the bot that sent it', function (): void {
    expect(rendered('**Hello** there'))->toBe("  **Hello** there\n")
        ->and(rendered(Markdown::make('**Hello** there')))->toBe("  Hello there\n");
});

it('wraps long lines at the width it is given', function (): void {
    expect(rendered('one two three four five', 9))->toBe("  one two\n  three\n  four five\n");
});

it('keeps blank lines and indentation inside a message', function (): void {
    expect(rendered("First\n\n    Indented"))->toBe("  First\n\n      Indented\n");
});

it('escapes console formatting tags in message text', function (): void {
    expect(rendered('Run <info>php artisan</info>'))->toBe("  Run <info>php artisan</info>\n");
});

it('renders a card title above its subtitle', function (): void {
    $card = Card::make('Deployment')->withSubtitle('production')->add(Text::make('Shipped.'));

    expect(rendered($card))->toBe("  Deployment\n  production\n\n  Shipped.\n");
});

it('renders every card element', function (): void {
    $card = Card::make('Report')->withChildren(
        Text::make('All good.'),
        Divider::make(),
        Image::make('https://laravel.com/logo.png', 'The logo'),
        Link::make('Docs', 'https://laravel.com/docs'),
        Fields::make(Field::make('Status', 'Passing'), Field::make('Owner', 'nuno')),
        Section::make(Text::make('Nested.'), Divider::make()),
    );

    expect(rendered($card))
        ->toContain('All good.')
        ->toContain(str_repeat('─', 20))
        ->toContain('image', 'The logo')
        ->toContain('Docs', 'https://laravel.com/docs')
        ->toContain('  Status  Passing')
        ->toContain('  Owner   nuno')
        ->toContain('Nested.');
});

it('aligns table columns and prints the caption last', function (): void {
    $table = Table::make()
        ->withHeaders(['Job', 'State'])
        ->row(['deploy', 'queued'])
        ->row(['prune', 'done'])
        ->withCaption('Two jobs');

    expect(rendered(Card::make()->add($table)))->toBe(implode("\n", [
        '  Job      State',
        '  ──────   ──────',
        '  deploy   queued',
        '  prune    done',
        '  Two jobs',
        '',
    ]));
});

it('numbers every control below the card body', function (): void {
    $card = Card::make('Approval required')->withChildren(
        Text::make('The agent wants to use: search'),
        Actions::make(
            Button::make('approve')->withLabel('Approve')->withValue('yes'),
            Button::make('reject')->withLabel('Reject'),
            LinkButton::make('Docs', 'https://laravel.com/docs'),
        ),
    );

    expect(rendered($card))->toContain(' 1  Approve', ' 2  Reject', ' 3  Docs https://laravel.com/docs');
});

it('collects buttons, link buttons, and select options in render order', function (): void {
    $card = Card::make()->withChildren(
        Actions::make(Button::make('approve')->withLabel('Approve')->withValue('yes')),
        Section::make(Actions::make(
            LinkButton::make('Docs', 'https://laravel.com/docs'),
            Select::make('size')->withLabel('Size')->option('Large', 'lg'),
            Select::make('plan')->option('Pro', 'pro'),
        )),
        Text::make('Ignored.'),
    );

    $actions = TerminalRenderer::actions($card);

    expect($actions)->toHaveCount(4)
        ->and($actions->map(fn (TerminalAction $action): string => $action->label())->all())
        ->toBe(['Approve', 'Docs', 'Size: Large', 'Pro'])
        ->and($actions->map(fn (TerminalAction $action): ?string => $action->id())->all())
        ->toBe(['approve', null, 'size', 'plan'])
        ->and($actions->map(fn (TerminalAction $action): ?string => $action->value())->all())
        ->toBe(['yes', null, 'lg', 'pro'])
        ->and($actions->last()->url())->toBeNull()
        ->and($actions->get(1)->url())->toBe('https://laravel.com/docs');
});

it('falls back to the card text when the card renders nothing', function (): void {
    expect(rendered(Card::make()->withFallback('Nothing to show')))->toBe("  Nothing to show\n");
});

it('collects radio select options as actions', function (): void {
    $card = Card::make()->add(Actions::make(RadioSelect::make('size')->option('Large', 'lg')));

    expect(TerminalRenderer::actions($card)->first()->value())->toBe('lg');
});

it('formats card text as markdown unless it is raw', function (): void {
    expect(rendered(Card::make()->add(Text::make('**Shipped** today'))))->toContain('Shipped today')
        ->and(rendered(Card::make()->add(Text::make('**Shipped** today')->asRaw())))->toContain('**Shipped** today');
});
