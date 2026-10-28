<?php

declare(strict_types=1);

namespace Laravel\Converse\Events;

use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Converse\Events\Concerns\InteractsWithWebTurn;
use Laravel\Converse\Thread;

class WebApprovalRequested
{
    use InteractsWithWebTurn;

    /**
     * @param  list<PendingApproval>  $approvals
     */
    public function __construct(
        protected Thread $thread,
        protected string $runId,
        protected array $approvals,
    ) {}

    /**
     * @return list<PendingApproval>
     */
    public function approvals(): array
    {
        return $this->approvals;
    }
}
