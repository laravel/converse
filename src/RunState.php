<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Laravel\Converse\Enums\RunStatus;

readonly class RunState
{
    public function __construct(
        public string $id,
        public RunStatus $status,
        public int $lastSequence,
        public int $streamVersion,
        public ?string $promptMessageId = null,
    ) {}
}
