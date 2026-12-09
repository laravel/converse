<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Drivers\WhatsApp\InteractiveRenderer;
use Laravel\Converse\Exceptions\InvalidCardException;

it('renders a card without actions as formatted text', function (): void {
    $payload = InteractiveRenderer::render(
        Card::make('Status')->withSubtitle('Ready')->add(Text::make('**All good**')),
    );

    expect($payload)->toBe([
        'type' => 'text',
        'text' => [
            'preview_url' => false,
            'body' => "Status\n\nReady\n\n*All good*",
        ],
    ]);
});

it('renders up to three buttons as reply buttons', function (): void {
    $payload = InteractiveRenderer::render(Card::make('Review')->add(Actions::make(
        Button::make('approve')->withLabel('Approve')->withValue('1234'),
        Button::make('reject')->withLabel('Reject'),
    )));

    expect($payload['type'])->toBe('interactive')
        ->and($payload['interactive']['type'])->toBe('button')
        ->and($payload['interactive']['body']['text'])->toBe('Review')
        ->and($payload['interactive']['action']['buttons'])->toBe([
            ['type' => 'reply', 'reply' => ['id' => 'approve|1234', 'title' => 'Approve']],
            ['type' => 'reply', 'reply' => ['id' => 'reject', 'title' => 'Reject']],
        ]);
});

it('renders more than three choices as a list message', function (): void {
    $payload = InteractiveRenderer::render(Card::make('Pick')->add(Actions::make(
        Button::make('a')->withLabel('A'),
        Button::make('b')->withLabel('B'),
        Button::make('c')->withLabel('C'),
        Button::make('d')->withLabel('D'),
    )));

    expect($payload['interactive']['type'])->toBe('list')
        ->and($payload['interactive']['action']['button'])->toBe('Pick')
        ->and($payload['interactive']['action']['sections'][0]['rows'])->toHaveCount(4)
        ->and($payload['interactive']['action']['sections'][0]['rows'][0])->toBe([
            'id' => 'a',
            'title' => 'A',
        ]);
});

it('renders selects as list rows', function (): void {
    $payload = InteractiveRenderer::render(Card::make('Update')->add(Actions::make(
        Select::make('priority')->withLabel('Priority')->option('High', 'high')->option('Low', 'low'),
    )));

    expect($payload['interactive']['type'])->toBe('list')
        ->and($payload['interactive']['action']['sections'][0]['rows'])->toBe([
            ['id' => 'priority|high', 'title' => 'High', 'description' => 'Priority'],
            ['id' => 'priority|low', 'title' => 'Low', 'description' => 'Priority'],
        ]);
});

it('sends a raw WhatsApp payload instead of the portable elements', function (): void {
    $raw = ['type' => 'interactive', 'interactive' => ['type' => 'button', 'body' => ['text' => 'Native']]];

    expect(InteractiveRenderer::render(Card::make('Ignored')->withRaw('whatsapp', $raw)))->toBe($raw);
});

it('rejects actions that exceed WhatsApp reply id limits', function (): void {
    InteractiveRenderer::render(Card::make('x')->add(Actions::make(
        Button::make(str_repeat('a', 300))->withLabel('Too long'),
    )));
})->throws(InvalidCardException::class);

it('renders a single link button as a CTA URL message', function (): void {
    $payload = InteractiveRenderer::render(Card::make('Docs')->add(Actions::make(
        LinkButton::make('Open docs', 'https://laravel.com/docs'),
    )));

    expect($payload)->toBe([
        'type' => 'interactive',
        'interactive' => [
            'type' => 'cta_url',
            'body' => ['text' => 'Docs'],
            'action' => [
                'name' => 'cta_url',
                'parameters' => [
                    'display_text' => 'Open docs',
                    'url' => 'https://laravel.com/docs',
                ],
            ],
        ],
    ]);
});

it('falls back to body text when a link button is mixed with reply buttons', function (): void {
    $payload = InteractiveRenderer::render(Card::make('Mixed')->add(Actions::make(
        Button::make('ok')->withLabel('OK'),
        LinkButton::make('Site', 'https://example.com'),
    )));

    expect($payload['interactive']['type'])->toBe('button')
        ->and($payload['interactive']['body']['text'])->toContain('Site: https://example.com');
});
