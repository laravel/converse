<?php

declare(strict_types=1);

namespace Laravel\Converse\Enums;

enum WebExecution: string
{
    case Auto = 'auto';

    case Sync = 'sync';

    case Queued = 'queued';
}
