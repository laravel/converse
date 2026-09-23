<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Laravel\Converse\Runs\RunEventWriter;

interface Turn
{
    public function name(): string;

    public function run(RunEventWriter $events): void;
}
