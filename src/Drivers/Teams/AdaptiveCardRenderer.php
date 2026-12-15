<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Teams;

use Illuminate\Container\Container;
use Illuminate\Support\Collection;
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
use Laravel\Converse\Cards\Option;
use Laravel\Converse\Cards\RadioSelect;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Table;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Drivers\PlaceholderTokens;
use Laravel\Converse\Enums\ButtonStyle;
use Laravel\Converse\Routing\CallbackRegistry;

/**
 * @implements CardRenderer<array<int, array<string, mixed>>>
 * @implements ActionRenderer<array{input: array<string, mixed>|null, action: array<string, mixed>}>
 */
class AdaptiveCardRenderer implements ActionRenderer, CardRenderer
{
    public const string CONTENT_TYPE = 'application/vnd.microsoft.card.adaptive';

    public const string ACTION_KEY = 'converse_action';

    public const string VALUE_KEY = 'converse_value';

    public const string SELECT_KEY = 'converse_select';

    /**
     * @var array<string, string>
     *
     * @see https://learn.microsoft.com/en-us/microsoftteams/platform/task-modules-and-cards/cards/cards-format#codeblock-in-adaptive-cards
     */
    protected const array LANGUAGES = [
        'bash' => 'Bash', 'sh' => 'Bash', 'shell' => 'Bash', 'c' => 'C', 'cpp' => 'C++', 'csharp' => 'C#', 'cs' => 'C#',
        'css' => 'CSS', 'go' => 'Go', 'graphql' => 'GraphQL', 'html' => 'HTML', 'java' => 'Java', 'javascript' => 'JavaScript',
        'js' => 'JavaScript', 'json' => 'JSON', 'perl' => 'Perl', 'php' => 'PHP', 'powershell' => 'PowerShell',
        'python' => 'Python', 'py' => 'Python', 'sql' => 'SQL', 'typescript' => 'TypeScript', 'ts' => 'TypeScript', 'xml' => 'XML',
    ];

    /** @return array<string, mixed> */
    public static function render(Card $card): array
    {
        $card = Container::getInstance()->make(CallbackRegistry::class)->prepare($card, 'teams');

        if (array_key_exists('teams', $card->raw())) {
            return $card->raw()['teams'];
        }

        $body = [];

        if ($card->title() !== null) {
            $body[] = ['type' => 'TextBlock', 'text' => $card->title(), 'size' => 'Large', 'weight' => 'Bolder', 'wrap' => true];
        }

        if ($card->subtitle() !== null) {
            $body[] = ['type' => 'TextBlock', 'text' => $card->subtitle(), 'isSubtle' => true, 'spacing' => 'None', 'wrap' => true];
        }

        return [
            '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
            'type' => 'AdaptiveCard',
            'version' => '1.5',
            'body' => [...$body, ...new static()->elements($card->children())],
            'msteams' => ['width' => 'Full'],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderText(Text $text): array
    {
        $elements = [];
        $content = PlaceholderTokens::strip($text->text());
        $offset = 0;

        preg_match_all(PlaceholderTokens::FENCE, $content, $fences, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($fences as $fence) {
            $elements[] = $this->textBlock(substr($content, $offset, $fence[0][1] - $offset));
            $elements[] = [
                'type' => 'CodeBlock',
                'codeSnippet' => $fence[3][0],
                'language' => static::LANGUAGES[strtolower($fence[2][0])] ?? 'PlainText',
            ];
            $offset = $fence[0][1] + strlen($fence[0][0]);
        }

        $elements[] = $this->textBlock(substr($content, $offset));

        return array_values(array_filter($elements));
    }

    /** @return array<string, mixed>|null */
    protected function textBlock(string $text): ?array
    {
        $text = trim($text);

        return $text === '' ? null : ['type' => 'TextBlock', 'text' => $text, 'wrap' => true];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderImage(Image $image): array
    {
        return [['type' => 'Image', 'url' => $image->url(), 'altText' => $image->alt() ?? 'Card image']];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderDivider(Divider $divider): array
    {
        return [['type' => 'Container', 'separator' => true, 'spacing' => 'Medium', 'items' => []]];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderLink(Link $link): array
    {
        return [['type' => 'TextBlock', 'text' => '['.$link->label().']('.$link->url().')', 'wrap' => true]];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderFields(Fields $fields): array
    {
        return [[
            'type' => 'FactSet',
            'facts' => $fields->children()->map(fn (Field $field): array => ['title' => $field->label(), 'value' => $field->value()])->values()->all(),
        ]];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderTable(Table $table): array
    {
        $cell = fn (string $value): array => ['type' => 'TableCell', 'items' => [['type' => 'TextBlock', 'text' => $value, 'wrap' => true]]];

        return [
            ...($table->caption() === null ? [] : [['type' => 'TextBlock', 'text' => $table->caption(), 'weight' => 'Bolder', 'wrap' => true]]),
            [
                'type' => 'Table',
                'firstRowAsHeader' => true,
                'columns' => array_fill(0, count($table->headers()), ['width' => 1]),
                'rows' => $table->rows()->prepend($table->headers())
                    ->map(fn (array $row): array => ['type' => 'TableRow', 'cells' => array_map($cell, $row)])
                    ->values()
                    ->all(),
            ],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderSection(Section $section): array
    {
        return [['type' => 'Container', 'items' => $this->elements($section->children())]];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderActions(Actions $actions): array
    {
        $rendered = $actions->children()->map(fn (ActionElement $action): array => $action->renderWith($this));

        return [
            ...$rendered->pluck('input')->filter()->values()->all(),
            ['type' => 'ActionSet', 'actions' => $rendered->pluck('action')->values()->all()],
        ];
    }

    /** @return array{input: null, action: array<string, mixed>} */
    public function renderButton(Button $button): array
    {
        return ['input' => null, 'action' => [
            'type' => 'Action.Submit',
            'title' => $button->label(),
            'data' => [static::ACTION_KEY => $button->id(), static::VALUE_KEY => $button->value()],
            ...match ($button->style()) {
                ButtonStyle::Primary => ['style' => 'positive'],
                ButtonStyle::Danger => ['style' => 'destructive'],
                ButtonStyle::Default => [],
            },
        ]];
    }

    /** @return array{input: null, action: array<string, mixed>} */
    public function renderLinkButton(LinkButton $button): array
    {
        return ['input' => null, 'action' => ['type' => 'Action.OpenUrl', 'title' => $button->label(), 'url' => $button->url()]];
    }

    /** @return array{input: array<string, mixed>, action: array<string, mixed>} */
    public function renderSelect(Select $select): array
    {
        return [
            'input' => [
                'type' => 'Input.ChoiceSet',
                'id' => $select->id(),
                'style' => $select instanceof RadioSelect ? 'expanded' : 'compact',
                'choices' => $select->options()->map(fn (Option $option): array => ['title' => $option->label(), 'value' => $option->value()])->all(),
                ...($select->label() === null ? [] : ['label' => $select->label()]),
                ...($select->placeholder() === null ? [] : ['placeholder' => $select->placeholder()]),
            ],
            'action' => [
                'type' => 'Action.Submit',
                'title' => __('Submit'),
                'data' => [static::ACTION_KEY => $select->id(), static::SELECT_KEY => $select->id()],
            ],
        ];
    }

    /** @return array{input: array<string, mixed>, action: array<string, mixed>} */
    public function renderRadioSelect(RadioSelect $select): array
    {
        return $this->renderSelect($select);
    }

    /**
     * @param  Collection<int, CardElement>  $elements
     * @return array<int, array<string, mixed>>
     */
    protected function elements(Collection $elements): array
    {
        return $elements->flatMap(fn (CardElement $element): array => $element->renderWith($this))->values()->all();
    }
}
