<?php

declare(strict_types=1);

namespace Laravel\Converse;

class RunState
{
    public function __construct(
        protected string $id,
        protected int $lastSequence,
        protected int $streamVersion,
        protected ?string $promptMessageId = null,
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    public function lastSequence(): int
    {
        return $this->lastSequence;
    }

    public function streamVersion(): int
    {
        return $this->streamVersion;
    }

    public function promptMessageId(): ?string
    {
        return $this->promptMessageId;
    }
}
