<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Illuminate\Support\Collection;
use Laravel\Converse\Cards\ActionElement;
use Laravel\Converse\Cards\ActionRenderer;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\CardElement;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\Option;
use Laravel\Converse\Cards\RadioSelect;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Markdown;

/** @implements ActionRenderer<Collection<int, array<string, string>>> */
class CardRenderer implements ActionRenderer
{
    /**
     * @return array<string, mixed>
     */
    public static function render(Card|Markdown|string $content): array
    {
        if (! $content instanceof Card) {
            return ['text' => (string) $content];
        }

        $content->validate();

        return array_filter([
            'title' => $content->title(),
            'subtitle' => $content->subtitle(),
            'text' => $content->fallbackText(),
            'actions' => static::actions($content)->all(),
        ], fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /**
     * @return Collection<int, array<string, string>>
     */
    public static function actions(Card $card): Collection
    {
        return new static()->gather($card->children());
    }

    /**
     * @param  Collection<int, CardElement>  $elements
     * @return Collection<int, array<string, string>>
     */
    protected function gather(Collection $elements): Collection
    {
        return $elements->flatMap(function (CardElement $element): Collection {
            if ($element instanceof Section) {
                return $this->gather($element->children());
            }

            return $element instanceof Actions
                ? $element->children()->flatMap(fn (ActionElement $action): Collection => $action->renderWith($this))
                : collect();
        })->values();
    }

    /** @return Collection<int, array<string, string>> */
    public function renderButton(Button $button): Collection
    {
        return collect([static::entry([
            'id' => $button->id(),
            'label' => $button->label(),
            'value' => $button->value(),
            'url' => $button->url(),
            'style' => $button->style(),
        ])]);
    }

    /** @return Collection<int, array<string, string>> */
    public function renderLinkButton(LinkButton $button): Collection
    {
        return collect([static::entry(['label' => $button->label(), 'url' => $button->url()])]);
    }

    /** @return Collection<int, array<string, string>> */
    public function renderSelect(Select $select): Collection
    {
        return $select->options()->map(fn (Option $option): array => static::entry([
            'id' => $select->id(),
            'label' => $select->label() === null ? $option->label() : $select->label().': '.$option->label(),
            'value' => $option->value(),
        ]));
    }

    /** @return Collection<int, array<string, string>> */
    public function renderRadioSelect(RadioSelect $select): Collection
    {
        return $this->renderSelect($select);
    }

    /**
     * @param  array<string, string|null>  $values
     * @return array<string, string>
     */
    protected static function entry(array $values): array
    {
        return array_filter($values, fn (?string $value): bool => $value !== null);
    }
}
