<?php

declare(strict_types=1);

namespace Laravel\Converse\Storage\Concerns;

use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Exceptions\ShouldNotHappenException;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\Storage\PausedApproval;
use Laravel\Converse\Thread;

trait StoresApprovals
{
    public function putApproval(Thread $thread, string $token, ApprovalContinuation $continuation, int $seconds): void
    {
        $this->threadRow($thread, create: true);

        $this->withLockedThreadRow($thread, function (?ThreadModel $threadRow) use ($token, $continuation, $seconds): void {
            $approvals = $this->unexpiredApprovals($threadRow)
                ->map(fn (PausedApproval $approval): PausedApproval => $approval->withoutAwaitingReply())
                ->put($token, new PausedApproval(
                    continuation: ConverseManager::threadModel()::currentEncrypter()->encrypt($continuation),
                    user: $continuation->user(),
                    expiresAt: Date::now()->addSeconds($seconds)->getTimestamp(),
                ));

            $threadRow?->forceFill(['pending_approvals' => $approvals])->save();
        });
    }

    public function pendingApproval(Thread $thread): ?string
    {
        return $this->withLockedThreadRow($thread, function (?ThreadModel $threadRow): ?string {
            $approvals = $this->unexpiredApprovals($threadRow);

            if ($approvals->count() < Collection::make($threadRow?->pending_approvals)->count()) {
                $threadRow?->forceFill(['pending_approvals' => $approvals])->save();
            }

            return $approvals
                ->filter(fn (PausedApproval $approval): bool => $approval->isAwaitingReply())
                ->keys()
                ->first();
        });
    }

    public function consumeApproval(Thread $thread, string $token, string $user): ?ApprovalContinuation
    {
        return $this->withLockedThreadRow($thread, function (?ThreadModel $threadRow) use ($token, $user): ?ApprovalContinuation {
            $approvals = $this->unexpiredApprovals($threadRow);
            $approval = $approvals->get($token);

            if (! $approval instanceof PausedApproval || ! $approval->canBeDecidedBy($user)) {
                return null;
            }

            $continuation = ConverseManager::threadModel()::currentEncrypter()->decrypt($approval->continuation());

            if (! $continuation instanceof ApprovalContinuation) {
                throw new ShouldNotHappenException("Approval [{$token}] holds no continuation.");
            }

            $threadRow?->forceFill(['pending_approvals' => $approvals->except([$token])])->save();

            return $continuation;
        });
    }

    /**
     * @template TReturn
     *
     * @param  Closure(ThreadModel|null): TReturn  $callback
     * @return TReturn
     */
    protected function withLockedThreadRow(Thread $thread, Closure $callback): mixed
    {
        $query = ConverseManager::threadModel()::query();

        return $query->getConnection()->transaction(
            fn (): mixed => $callback($query->where($this->threadAttributes($thread))->lockForUpdate()->first()),
        );
    }

    /**
     * @return Collection<string, PausedApproval>
     */
    protected function unexpiredApprovals(?ThreadModel $threadRow): Collection
    {
        return Collection::make($threadRow?->pending_approvals)
            ->reject(fn (PausedApproval $approval): bool => $approval->isExpired());
    }
}
