<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Generator;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Exceptions\RunNoLongerLiveException;
use Laravel\Converse\Exceptions\RunNotFoundException;
use Laravel\Converse\RunState;
use Laravel\Converse\Thread;

interface RunStore
{
    public function claim(Thread $thread, string $runId, int $streamVersion, int $timeoutSeconds, RunStatus $status = RunStatus::Running): bool;

    public function start(string $runId, int $timeoutSeconds): bool;

    /**
     * @param  list<array<string, mixed>>  $payloads
     *
     * @throws RunNoLongerLiveException
     * @throws RunNotFoundException
     */
    public function append(string $runId, array $payloads): int;

    /**
     * @return array<int, array{sequence: int, payload: array<mixed>}>
     */
    public function read(string $runId, int $after, int $limit = 200): array;

    /**
     * @param  list<array<string, mixed>>  $payloads
     */
    public function appendPrompt(string $runId, ?string $messageId, array $payloads): int;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function cancel(string $runId, array $payload): bool;

    public function lastSequence(string $runId): int;

    public function status(string $runId): RunStatus;

    public function finish(string $runId, RunStatus $status): void;

    public function liveRun(Thread $thread): ?RunState;

    public function findRun(Thread $thread, string $runId): ?RunState;

    public function lastInterruptedRun(Thread $thread): ?RunState;

    /**
     * @param  array<int, Thread>  $threads
     */
    public function latestThread(array $threads): ?Thread;

    /**
     * @return Generator<int, array{sequence: int, payload: array<mixed>}, mixed, array{reason: 'finished'|'idle', lastSequence: int}>
     */
    public function follow(string $runId, int $after, int $pollMilliseconds, int $idleMilliseconds): Generator;
}
