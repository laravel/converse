<?php

declare(strict_types=1);

namespace Laravel\Converse\Cards;

use Laravel\Converse\Exceptions\InvalidCardException;

/** @phpstan-consistent-constructor */
class RadioSelect extends Select
{
    public function validate(): void
    {
        parent::validate();

        if ($this->options->count() > 10) {
            throw new InvalidCardException('Portable radio selects support at most 10 options.');
        }
    }

    /**
     * @template TResult
     *
     * @param  ActionRenderer<TResult>  $renderer
     * @return TResult
     */
    public function renderWith(ActionRenderer $renderer): mixed
    {
        return $renderer->renderRadioSelect($this);
    }
}
