<?php

declare(strict_types=1);

use Laravel\Converse\Cards\ActionElement;
use Laravel\Converse\Cards\ActionRenderer;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\RadioSelect;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Drivers\Web\CardRenderer;
use Laravel\Converse\Markdown;

it('sends plain content as text with nothing to press', function (): void {
    expect(CardRenderer::render(Markdown::make('**Hi**')))->toBe(['text' => '**Hi**']);
});

it('gathers the controls nested inside a section', function (): void {
    $card = Card::make('Choose')->withSubtitle('Pick one')->add(Section::make(
        Actions::make(
            Select::make('size')->withLabel('Size')->option('Large', 'lg'),
            LinkButton::make('Docs', 'https://laravel.com'),
        ),
    ));

    expect(CardRenderer::render($card))->toBe([
        'title' => 'Choose',
        'subtitle' => 'Pick one',
        'text' => 'Choose',
        'actions' => [
            ['id' => 'size', 'label' => 'Size: Large', 'value' => 'lg'],
            ['label' => 'Docs', 'url' => 'https://laravel.com'],
        ],
    ]);
});

it('labels a select without one by its option', function (): void {
    $card = Card::make('Choose')->add(Actions::make(Select::make('size')->option('Large', 'lg')));

    expect(CardRenderer::actions($card)->all())->toBe([['id' => 'size', 'label' => 'Large', 'value' => 'lg']]);
});

it('offers each radio option as its own control', function (): void {
    $card = Card::make('Choose')->add(Actions::make(RadioSelect::make('tier')->option('Free', 'free')));

    expect(CardRenderer::actions($card)->all())->toBe([['id' => 'tier', 'label' => 'Free', 'value' => 'free']]);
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
            return $renderer->renderLinkButton(LinkButton::make('A custom action', 'https://laravel.com'));
        }
    };

    $card = Card::make('Deploy')->add(Actions::make($action));

    expect(CardRenderer::actions($card)->all())->toBe([['label' => 'A custom action', 'url' => 'https://laravel.com']]);
});
