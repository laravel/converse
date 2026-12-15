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
use Laravel\Converse\Drivers\Teams\AdaptiveCardRenderer;

it('renders ordered portable elements as an Adaptive Card', function (): void {
    $card = Card::make('Order #1234')
        ->withSubtitle('Awaiting review')
        ->withChildren(
            Text::make('Please review this order.'),
            Fields::make(Field::make('Customer', 'Jane'), Field::make('Total', '$120')),
            Divider::make(),
            Image::make('https://example.com/a.png'),
            Link::make('Open order', 'https://example.com/orders/1234'),
            Section::make(Text::make('Nested')),
            Actions::make(
                Button::make('approve')->withLabel('Approve')->withValue('1234')->primary(),
                Button::make('reject')->withLabel('Reject')->danger(),
                Button::make('later')->withLabel('Later'),
                LinkButton::make('View', 'https://example.com'),
            ),
        );

    $payload = AdaptiveCardRenderer::render($card);
    $actions = $payload['body'][8]['actions'];

    expect($payload['type'])->toBe('AdaptiveCard')
        ->and($payload['version'])->toBe('1.5')
        ->and(array_column($payload['body'], 'type'))->toBe(['TextBlock', 'TextBlock', 'TextBlock', 'FactSet', 'Container', 'Image', 'TextBlock', 'Container', 'ActionSet'])
        ->and($payload['body'][0]['text'])->toBe('Order #1234')
        ->and($payload['body'][1]['isSubtle'])->toBeTrue()
        ->and($payload['body'][3]['facts'])->toBe([['title' => 'Customer', 'value' => 'Jane'], ['title' => 'Total', 'value' => '$120']])
        ->and($payload['body'][5]['altText'])->toBe('Card image')
        ->and($payload['body'][6]['text'])->toBe('[Open order](https://example.com/orders/1234)')
        ->and($payload['body'][7]['items'][0]['text'])->toBe('Nested')
        ->and($actions[0])->toBe(['type' => 'Action.Submit', 'title' => 'Approve', 'data' => ['converse_action' => 'approve', 'converse_value' => '1234'], 'style' => 'positive'])
        ->and($actions[1]['style'])->toBe('destructive')
        ->and($actions[2])->not->toHaveKey('style')
        ->and($actions[3])->toBe(['type' => 'Action.OpenUrl', 'title' => 'View', 'url' => 'https://example.com']);
});

it('renders fenced code as a code block between text blocks', function (): void {
    $payload = AdaptiveCardRenderer::render(Card::make()->add(Text::make("Run this:\n```php\necho 1;\n```\nThen this:\n```\nls\n```")));

    expect($payload['body'])->toBe([
        ['type' => 'TextBlock', 'text' => 'Run this:', 'wrap' => true],
        ['type' => 'CodeBlock', 'codeSnippet' => 'echo 1;', 'language' => 'PHP'],
        ['type' => 'TextBlock', 'text' => 'Then this:', 'wrap' => true],
        ['type' => 'CodeBlock', 'codeSnippet' => 'ls', 'language' => 'PlainText'],
    ]);
});

it('renders selects as choice inputs submitted with their own button', function (): void {
    $payload = AdaptiveCardRenderer::render(Card::make('Update')->add(Actions::make(
        Select::make('priority')->withLabel('Priority')->withPlaceholder('Choose priority')->option('High', 'high')->option('Low', 'low'),
        RadioSelect::make('status')->option('Open', 'open'),
    )));

    [, $priority, $status, $set] = $payload['body'];

    expect($priority)->toBe([
        'type' => 'Input.ChoiceSet',
        'id' => 'priority',
        'style' => 'compact',
        'choices' => [['title' => 'High', 'value' => 'high'], ['title' => 'Low', 'value' => 'low']],
        'label' => 'Priority',
        'placeholder' => 'Choose priority',
    ])->and($status['style'])->toBe('expanded')
        ->and($set['actions'][0]['data'])->toBe(['converse_action' => 'priority', 'converse_select' => 'priority'])
        ->and($set['actions'][1]['data'])->toBe(['converse_action' => 'status', 'converse_select' => 'status']);
});

it('renders tables with a header row and caption', function (): void {
    $payload = AdaptiveCardRenderer::render(Card::make()->add(Table::make()->withCaption('Tasks')->withHeaders(['Name', 'Due'])->row(['Inspect', 'Friday'])));

    [$caption, $table] = $payload['body'];

    expect($caption['text'])->toBe('Tasks')
        ->and($table['firstRowAsHeader'])->toBeTrue()
        ->and($table['columns'])->toHaveCount(2)
        ->and($table['rows'][1]['cells'][1]['items'][0]['text'])->toBe('Friday');
});

it('sends a raw Teams payload instead of the portable elements', function (): void {
    $raw = ['type' => 'AdaptiveCard', 'version' => '1.6', 'body' => []];

    expect(AdaptiveCardRenderer::render(Card::make('Ignored')->withRaw('teams', $raw)))->toBe($raw);
});
