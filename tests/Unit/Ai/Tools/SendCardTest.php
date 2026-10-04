<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\SendCard;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Divider;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Image;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\RadioSelect;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Table;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Enums\ButtonStyle;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

beforeEach(function (): void {
    $this->fake = Converse::fake();
    $this->thread = new Thread('fake', 'channel-1', 'thread-1');

    $this->send = fn (array $arguments): string => app(ThreadContext::class)->for(
        $this->thread,
        fn (): string => new SendCard()->handle(new Request($arguments)),
    );
});

it('hydrates every element into a portable card', function (): void {
    $result = ($this->send)([
        'title' => 'Refund request',
        'subtitle' => 'Order 1042',
        'fallback' => 'Refund request for order 1042',
        'elements' => [
            ['type' => 'text', 'text' => 'A customer asked for a **refund**.'],
            ['type' => 'image', 'url' => 'https://example.com/receipt.png', 'alt' => 'Receipt'],
            ['type' => 'fields', 'fields' => [['label' => 'Amount', 'value' => '$42'], ['label' => 'Reason', 'value' => 'Damaged']]],
            ['type' => 'table', 'headers' => ['Item', 'Qty'], 'rows' => [['Mug', '2'], ['Plate', '1']], 'caption' => 'Line items'],
            ['type' => 'divider'],
            ['type' => 'actions', 'actions' => [
                ['type' => 'button', 'id' => 'approve', 'label' => 'Approve', 'value' => '1042', 'style' => 'primary', 'once' => true],
                ['type' => 'button', 'id' => 'reject', 'label' => 'Reject', 'style' => 'danger'],
                ['type' => 'link_button', 'label' => 'Open order', 'url' => 'https://example.com/orders/1042'],
                ['type' => 'select', 'id' => 'assignee', 'label' => 'Assign to', 'placeholder' => 'Pick someone', 'options' => [
                    ['label' => 'Alice', 'value' => 'U1', 'description' => 'Support lead'],
                    ['label' => 'Bob', 'value' => 'U2'],
                ]],
                ['type' => 'radio_select', 'id' => 'priority', 'options' => [['label' => 'High', 'value' => 'high']]],
            ]],
        ],
    ]);

    expect($result)->toBe('Card [fake-1] sent.');

    $card = $this->fake->sent()[0]['content'];

    expect($card)->toBeInstanceOf(Card::class)
        ->and($card->title())->toBe('Refund request')
        ->and($card->subtitle())->toBe('Order 1042')
        ->and($card->fallback())->toBe('Refund request for order 1042')
        ->and($card->raw())->toBeEmpty()
        ->and($this->fake->sent()[0]['thread'])->toEqual($this->thread);

    [$text, $image, $fields, $table, $divider, $actions] = $card->children()->all();

    expect($text)->toBeInstanceOf(Text::class)
        ->and($text->text())->toBe('A customer asked for a **refund**.')
        ->and($image)->toBeInstanceOf(Image::class)
        ->and($image->url())->toBe('https://example.com/receipt.png')
        ->and($image->alt())->toBe('Receipt')
        ->and($fields)->toBeInstanceOf(Fields::class)
        ->and($fields->children()->map->label()->all())->toBe(['Amount', 'Reason'])
        ->and($table)->toBeInstanceOf(Table::class)
        ->and($table->headers())->toBe(['Item', 'Qty'])
        ->and($table->rows()->all())->toBe([['Mug', '2'], ['Plate', '1']])
        ->and($table->caption())->toBe('Line items')
        ->and($divider)->toBeInstanceOf(Divider::class)
        ->and($actions)->toBeInstanceOf(Actions::class);

    [$approve, $reject, $link, $select, $radio] = $actions->children()->all();

    expect($approve)->toBeInstanceOf(Button::class)
        ->and($approve->id())->toBe('approve')
        ->and($approve->label())->toBe('Approve')
        ->and($approve->value())->toBe('1042')
        ->and($approve->style())->toBe(ButtonStyle::Primary)
        ->and($approve->isOnce())->toBeTrue()
        ->and($reject->label())->toBe('Reject')
        ->and($reject->value())->toBeNull()
        ->and($reject->style())->toBe(ButtonStyle::Danger)
        ->and($reject->isOnce())->toBeFalse()
        ->and($link)->toBeInstanceOf(LinkButton::class)
        ->and($link->url())->toBe('https://example.com/orders/1042')
        ->and($select)->toBeInstanceOf(Select::class)
        ->and($select)->not->toBeInstanceOf(RadioSelect::class)
        ->and($select->label())->toBe('Assign to')
        ->and($select->placeholder())->toBe('Pick someone')
        ->and($select->options()->map->value()->all())->toBe(['U1', 'U2'])
        ->and($select->options()[0]->description())->toBe('Support lead')
        ->and($radio)->toBeInstanceOf(RadioSelect::class)
        ->and($radio->id())->toBe('priority');
});

it('attaches raw driver payloads decoded from JSON', function (): void {
    ($this->send)([
        'title' => 'Release notes',
        'elements' => [['type' => 'text', 'text' => 'Version 2.0 has shipped.']],
        'raw' => '{"slack":{"blocks":[{"type":"section","text":{"type":"mrkdwn","text":"*2.0*"}}]},"telegram":{"text":"2.0 shipped"},"acme":{"text":"2.0"}}',
    ]);

    expect($this->fake->sent()[0]['content']->raw())->toBe([
        'slack' => ['blocks' => [['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '*2.0*']]]],
        'telegram' => ['text' => '2.0 shipped'],
        'acme' => ['text' => '2.0'],
    ]);
});

it('reports invalid raw JSON instead of sending', function (): void {
    $result = ($this->send)([
        'elements' => [['type' => 'text', 'text' => 'Hello']],
        'raw' => '{"slack": {"blocks": [',
    ]);

    expect($result)->toStartWith('The card is invalid: The raw payload is not valid JSON')
        ->and($this->fake->sent())->toBeEmpty();
});

it('reports raw payloads that are not keyed by platform', function (string $raw, string $error): void {
    $result = ($this->send)([
        'elements' => [['type' => 'text', 'text' => 'Hello']],
        'raw' => $raw,
    ]);

    expect($result)->toBe("The card is invalid: {$error}")
        ->and($this->fake->sent())->toBeEmpty();
})->with([
    'list' => ['[{"blocks": []}]', 'The raw payload must be a JSON object keyed by platform.'],
    'scalar payload' => ['{"slack": "blocks"}', 'The raw [slack] payload must be a JSON object.'],
    'numeric platform' => ['{"1": "blocks"}', 'The raw [1] payload must be a JSON object.'],
]);

it('reports an invalid card instead of sending', function (): void {
    $result = ($this->send)([
        'title' => 'Bad table',
        'elements' => [['type' => 'table', 'headers' => ['A', 'B'], 'rows' => [['only one']]]],
    ]);

    expect($result)->toBe('The card is invalid: Every portable table row must match the header column count.')
        ->and($this->fake->sent())->toBeEmpty();
});

it('reports an invalid action instead of sending', function (): void {
    $result = ($this->send)([
        'elements' => [['type' => 'actions', 'actions' => [['type' => 'button', 'id' => 'ok'], ['type' => 'link_button', 'label' => 'Docs', 'url' => 'ftp://example.com']]]],
    ]);

    expect($result)->toBe('The card is invalid: A portable link button URL must be an absolute HTTP URL.')
        ->and($this->fake->sent())->toBeEmpty();
});

it('rejects a card without elements', function (): void {
    new SendCard()->handle(new Request(['title' => 'Empty']));
})->throws(ValidationException::class, 'The elements field is required.');

it('rejects an unsupported element type', function (): void {
    new SendCard()->handle(new Request(['elements' => [['type' => 'section']]]));
})->throws(ValidationException::class);
