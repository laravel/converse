<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Laravel\Converse\Runs\RunEventWriter;

interface Turn
{
    public function name(): string;

    /**
     * @return list<array<string, mixed>>
     */
    public function begin(): array;

    public function run(RunEventWriter $events): void;
}
