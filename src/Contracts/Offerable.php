<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Laravel\Converse\Thread;

interface Offerable
{
    public function isOfferedTo(Thread $thread): bool;
}
