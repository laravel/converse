<?php

declare(strict_types=1);

namespace Laravel\Converse\Events;

use Laravel\Converse\Events\Concerns\InteractsWithWebTurn;
use Laravel\Converse\Thread;

class WebTurnAccepted
{
    use InteractsWithWebTurn;

    public function __construct(
        protected Thread $thread,
        protected string $runId,
        protected bool $firstTurn,
    ) {}

    public function isFirstTurn(): bool
    {
        return $this->firstTurn;
    }
}
