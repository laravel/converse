<?php

declare(strict_types=1);

namespace Laravel\Converse\Storage;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;
use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\Contracts\ApprovalStore;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Models\StoredApproval;
use Laravel\Converse\Thread;

class DatabaseApprovalStore implements ApprovalStore
{
    public function put(string $token, ApprovalContinuation $continuation, int $seconds): void
    {
        $this->newQuery()->getConnection()->transaction(function () use ($token, $continuation, $seconds): void {
            $this->newQuery()
                ->where('bot', $continuation->bot())
                ->where('thread', $continuation->threadId())
                ->update(['awaiting_reply' => false]);

            $this->newQuery()->updateOrCreate(['token' => $token], [
                'bot' => $continuation->bot(),
                'thread' => $continuation->threadId(),
                'user' => $continuation->user(),
                'continuation' => Crypt::encrypt($continuation),
                'awaiting_reply' => true,
                'expires_at' => Date::now()->addSeconds($seconds),
            ]);
        });
    }

    public function pendingFor(string $bot, Thread $thread): ?string
    {
        $token = $this->unexpired()
            ->where('bot', $bot)
            ->where('thread', $thread->encode())
            ->where('awaiting_reply', true)
            ->value('token');

        return is_string($token) ? $token : null;
    }

    public function consume(string $token, string $bot, Thread $thread, string $user): ?ApprovalContinuation
    {
        $approval = $this->unexpired()->whereKey($token)->first();

        if (! $approval instanceof StoredApproval || ! $this->canDecide($approval, $bot, $thread, $user)) {
            return null;
        }

        $deleted = $this->newQuery()->whereKey($token)->delete();

        if ($deleted === 0) {
            return null;
        }

        return $approval->toContinuation();
    }

    protected function canDecide(StoredApproval $approval, string $bot, Thread $thread, string $user): bool
    {
        return $approval->bot === $bot
            && $approval->thread === $thread->encode()
            && ($approval->user === null || $approval->user === $user);
    }

    /**
     * @return Builder<StoredApproval>
     */
    protected function unexpired(): Builder
    {
        return $this->newQuery()->where('expires_at', '>', Date::now());
    }

    /**
     * @return Builder<StoredApproval>
     */
    protected function newQuery(): Builder
    {
        return ConverseManager::approvalModel()::query();
    }
}
