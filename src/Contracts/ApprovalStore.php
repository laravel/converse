<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Laravel\Converse\Ai\ApprovalContinuation;
use Laravel\Converse\Thread;

interface ApprovalStore
{
    public function put(string $token, ApprovalContinuation $continuation, int $seconds): void;

    public function pendingFor(string $bot, Thread $thread): ?string;

    public function consume(string $token, string $bot, Thread $thread, string $user): ?ApprovalContinuation;
}
