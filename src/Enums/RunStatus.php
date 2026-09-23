<?php

declare(strict_types=1);

namespace Laravel\Converse\Enums;

enum RunStatus: string
{
    case Queued = 'queued';

    case Running = 'running';

    case Done = 'done';

    case Failed = 'failed';

    case Cancelled = 'cancelled';

    public function settled(): bool
    {
        return match ($this) {
            self::Done, self::Failed, self::Cancelled => true,
            self::Queued, self::Running => false,
        };
    }
}
