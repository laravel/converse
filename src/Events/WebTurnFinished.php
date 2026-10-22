<?php

declare(strict_types=1);

namespace Laravel\Converse\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Events\Concerns\InteractsWithWebTurn;
use Laravel\Converse\Thread;

class WebTurnFinished implements ShouldDispatchAfterCommit
{
    use InteractsWithWebTurn;

    public function __construct(
        protected Thread $thread,
        protected string $runId,
        protected RunStatus $status,
    ) {}

    public function status(): RunStatus
    {
        return $this->status;
    }
}
