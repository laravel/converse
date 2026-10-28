<?php

declare(strict_types=1);

namespace Laravel\Converse\Events;

use Laravel\Ai\Approvals\Decision;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Converse\Events\Concerns\InteractsWithWebTurn;
use Laravel\Converse\Thread;

class WebApprovalResolved
{
    use InteractsWithWebTurn;

    /**
     * @param  list<PendingApproval>  $approvals
     */
    public function __construct(
        protected Thread $thread,
        protected string $runId,
        protected array $approvals,
        protected Decisions $decisions,
    ) {}

    /**
     * @return list<PendingApproval>
     */
    public function approvals(): array
    {
        return $this->approvals;
    }

    public function decisions(): Decisions
    {
        return $this->decisions;
    }

    public function decisionFor(string $toolCallId): ?Decision
    {
        return $this->decisions->get($toolCallId) ?? $this->decisions->get('*');
    }
}
