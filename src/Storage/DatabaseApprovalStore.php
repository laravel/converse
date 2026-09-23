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
        $this->newQuery()->updateOrCreate(['token' => $token], [
            'bot' => $continuation->bot(),
            'thread' => $continuation->threadId(),
            'user' => $continuation->user(),
            'continuation' => Crypt::encrypt($continuation),
            'expires_at' => Date::now()->addSeconds($seconds),
        ]);
    }

    public function pendingFor(string $bot, Thread $thread): ?string
    {
        $token = $this->unexpired()
            ->where('bot', $bot)
            ->where('thread', $thread->encode())
            ->latest('created_at')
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
