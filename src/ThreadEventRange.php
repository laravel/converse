<?php

declare(strict_types=1);

namespace Laravel\Converse;

class ThreadEventRange
{
    public function __construct(
        protected int $previousSequence,
        protected int $lastSequence,
    ) {}

    public function previousSequence(): int
    {
        return $this->previousSequence;
    }

    public function lastSequence(): int
    {
        return $this->lastSequence;
    }
}
