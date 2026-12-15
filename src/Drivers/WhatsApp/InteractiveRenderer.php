<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\WhatsApp;

use Illuminate\Container\Container;
use Illuminate\Support\Str;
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
use Laravel\Converse\Cards\Option;
use Laravel\Converse\Cards\RadioSelect;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Table;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Exceptions\InvalidCardException;
use Laravel\Converse\Routing\CallbackRegistry;

/**
 * @implements CardRenderer<string>
 * @implements ActionRenderer<string>
 */
class InteractiveRenderer implements ActionRenderer, CardRenderer
{
    protected const int MAX_REPLY_BUTTONS = 3;

    protected const int MAX_LIST_ROWS = 10;

    protected const int BUTTON_TITLE = 20;

    protected const int LIST_TITLE = 24;

    protected const int LIST_DESCRIPTION = 72;

    protected const int BODY = 1024;

    /** @var array<int, array{id: string, title: string, description?: string}> */
    protected array $rows = [];

    /** @var array<int, LinkButton> */
    protected array $linkButtons = [];

    protected bool $list = false;

    /**
     * @return array<string, mixed>
     */
    public static function render(Card $card): array
    {
        $card = Container::getInstance()->make(CallbackRegistry::class)->prepare($card, 'whatsapp');

        return $card->raw()['whatsapp'] ?? new static()->payload($card);
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(Card $card): array
    {
        $body = $this->body($card);

        if ($this->rows === [] && count($this->linkButtons) === 1) {
            return $this->ctaMessage($body, $this->linkButtons[0]);
        }

        if ($this->linkButtons !== []) {
            $body = collect([$body, ...array_map(
                fn (LinkButton $button): string => $button->fallbackText(),
                $this->linkButtons,
            )])->filter(fn (string $part): bool => $part !== '')->implode("\n\n");
        }

        if ($this->rows === []) {
            return [
                'type' => 'text',
                'text' => [
                    'preview_url' => Str::contains($body, ['http://', 'https://']),
                    'body' => $body,
                ],
            ];
        }

        if (count($this->rows) > static::MAX_LIST_ROWS) {
            throw new InvalidCardException('WhatsApp cards support at most '.static::MAX_LIST_ROWS.' interactive choices.');
        }

        if (Str::length($body) > static::BODY) {
            throw new InvalidCardException('WhatsApp card body exceeds the 1024 character limit.');
        }

        return [
            'type' => 'interactive',
            'interactive' => $this->list || count($this->rows) > static::MAX_REPLY_BUTTONS
                ? $this->listMessage($card, $body)
                : $this->buttonMessage($body),
        ];
    }

    protected function body(Card $card): string
    {
        $parts = collect([
            $card->title() ?? '',
            $card->subtitle() ?? '',
        ])->concat($card->children()->map(fn (CardElement $child): string => $child->renderWith($this)));

        $body = $parts->filter(fn (string $part): bool => $part !== '')->implode("\n\n");
        $body = $body === '' ? $card->fallbackText() : $body;
        $body = MarkdownRenderer::render($body);

        if ($body === '' && $this->rows === [] && $this->linkButtons === []) {
            throw new InvalidCardException('WhatsApp interactive messages require body text.');
        }

        if ($body === '' && ($this->rows !== [] || count($this->linkButtons) === 1)) {
            $body = $card->fallbackText() !== '' ? MarkdownRenderer::render($card->fallbackText()) : '…';
        }

        if (Str::length($body) > static::BODY) {
            throw new InvalidCardException('WhatsApp card body exceeds the 1024 character limit.');
        }

        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    protected function ctaMessage(string $body, LinkButton $button): array
    {
        if ($body === '') {
            $body = $button->label();
        }

        return [
            'type' => 'interactive',
            'interactive' => [
                'type' => 'cta_url',
                'body' => ['text' => $body],
                'action' => [
                    'name' => 'cta_url',
                    'parameters' => [
                        'display_text' => Str::limit($button->label(), static::BUTTON_TITLE, ''),
                        'url' => $button->url(),
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function buttonMessage(string $body): array
    {
        return [
            'type' => 'button',
            'body' => ['text' => $body],
            'action' => [
                'buttons' => array_map(fn (array $row): array => [
                    'type' => 'reply',
                    'reply' => ['id' => $row['id'], 'title' => Str::limit($row['title'], static::BUTTON_TITLE, '')],
                ], $this->rows),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function listMessage(Card $card, string $body): array
    {
        $button = Str::limit($card->title() ?? __('Choose'), static::BUTTON_TITLE, '');

        return [
            'type' => 'list',
            'body' => ['text' => $body],
            'action' => [
                'button' => $button === '' ? __('Choose') : $button,
                'sections' => [[
                    'rows' => array_map(fn (array $row): array => array_filter([
                        'id' => $row['id'],
                        'title' => Str::limit($row['title'], static::LIST_TITLE, ''),
                        'description' => filled($row['description'] ?? null)
                            ? Str::limit((string) $row['description'], static::LIST_DESCRIPTION, '')
                            : null,
                    ], fn (mixed $value): bool => $value !== null && $value !== ''), $this->rows),
                ]],
            ],
        ];
    }

    public function renderText(Text $text): string
    {
        return $text->text();
    }

    public function renderImage(Image $image): string
    {
        return $image->alt() ?? $image->url();
    }

    public function renderDivider(Divider $divider): string
    {
        return '---';
    }

    public function renderLink(Link $link): string
    {
        return $link->label().' ('.$link->url().')';
    }

    public function renderFields(Fields $fields): string
    {
        return $fields->children()
            ->map(fn (Field $field): string => $field->label().': '.$field->value())
            ->implode("\n");
    }

    public function renderTable(Table $table): string
    {
        $rows = $table->rows()->prepend($table->headers())
            ->map(fn (array $row): string => implode(' | ', $row))
            ->implode("\n");

        return collect([$table->caption() ?? '', $rows])->filter()->implode("\n");
    }

    public function renderSection(Section $section): string
    {
        return $section->children()
            ->map(fn (CardElement $child): string => $child->renderWith($this))
            ->filter()
            ->implode("\n\n");
    }

    public function renderActions(Actions $actions): string
    {
        $parts = [];

        foreach ($actions->children() as $action) {
            $parts[] = $action->renderWith($this);
        }

        return collect($parts)->filter(fn (string $part): bool => $part !== '')->implode("\n");
    }

    public function renderButton(Button $button): string
    {
        $this->rows = [...$this->rows, [
            'id' => static::callback($button->id(), $button->value()),
            'title' => $button->label(),
        ]];

        return '';
    }

    public function renderLinkButton(LinkButton $button): string
    {
        $this->linkButtons = [...$this->linkButtons, $button];

        return '';
    }

    public function renderSelect(Select $select): string
    {
        $this->list = true;
        $this->rows = [
            ...$this->rows,
            ...$select->options()->map(fn (Option $option): array => [
                'id' => static::callback($select->id(), $option->value()),
                'title' => $option->label(),
                'description' => $select->label() ?? '',
            ])->all(),
        ];

        return $select->label() ?? $select->placeholder() ?? '';
    }

    public function renderRadioSelect(RadioSelect $select): string
    {
        return $this->renderSelect($select);
    }

    protected static function callback(string $id, ?string $value): string
    {
        if (str_contains($id, '|')) {
            throw new InvalidCardException("WhatsApp card action [{$id}] may not contain [|].");
        }

        $callback = $id.($value === null ? '' : '|'.$value);

        if (strlen($callback) > 256) {
            throw new InvalidCardException("WhatsApp card action [{$id}] exceeds the 256 character reply id limit.");
        }

        return $callback;
    }
}
