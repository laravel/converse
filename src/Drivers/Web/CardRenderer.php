<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Illuminate\Support\Collection;
use Laravel\Converse\Cards\ActionElement;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\CardElement;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\Option;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Markdown;

class CardRenderer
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
        return static::gather($card->children());
    }

    /**
     * @param  Collection<int, CardElement>  $elements
     * @return Collection<int, array<string, string>>
     */
    protected static function gather(Collection $elements): Collection
    {
        return $elements->flatMap(function (CardElement $element): Collection {
            if ($element instanceof Section) {
                return static::gather($element->children());
            }

            return $element instanceof Actions
                ? $element->children()->flatMap(static::control(...))
                : collect();
        })->values();
    }

    /**
     * @return Collection<int, array<string, string>>
     */
    protected static function control(ActionElement $element): Collection
    {
        if ($element instanceof Select) {
            return $element->options()->map(fn (Option $option): array => static::entry([
                'id' => $element->id(),
                'label' => $element->label() === null ? $option->label() : $element->label().': '.$option->label(),
                'value' => $option->value(),
            ]));
        }

        if ($element instanceof Button) {
            return collect([static::entry([
                'id' => $element->id(),
                'label' => $element->label(),
                'value' => $element->value(),
                'url' => $element->url(),
                'style' => $element->style(),
            ])]);
        }

        return collect([static::entry([
            'label' => $element instanceof LinkButton ? $element->label() : $element->fallbackText(),
            'url' => $element instanceof LinkButton ? $element->url() : null,
        ])]);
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
