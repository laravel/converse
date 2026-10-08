<?php

declare(strict_types=1);

namespace Laravel\Converse;

class RunState
{
    public function __construct(
        protected string $id,
        protected ?int $firstSequence = null,
        protected ?string $promptMessageId = null,
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    public function firstSequence(): ?int
    {
        return $this->firstSequence;
    }

    public function promptMessageId(): ?string
    {
        return $this->promptMessageId;
    }
}
