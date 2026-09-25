<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Laravel\Converse\Enums\Capability;

interface RequiresCapability
{
    public function capability(): Capability;
}
