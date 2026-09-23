<?php

declare(strict_types=1);

namespace Laravel\Converse\Storage;

use DateTimeInterface;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Enums\ThreadType;
use Laravel\Converse\Exceptions\RunNoLongerLiveException;
use Laravel\Converse\Exceptions\RunNotFoundException;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Models\RunEvent;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\RunState;
use Laravel\Converse\Thread;

class DatabaseRunStore implements RunStore
{
    public function claim(Thread $thread, string $runId, int $streamVersion, int $timeoutSeconds, RunStatus $status = RunStatus::Running): bool
    {
        $threadRow = $this->threadRow($thread);

        $this->expireStaleRuns($threadRow->id);

        try {
            $this->newRunQuery()->create([
                'id' => $runId,
                'thread_id' => $threadRow->id,
                'claim' => Run::liveClaim($threadRow->id),
                'status' => $status,
                'stream_version' => $streamVersion,
                'timeout_seconds' => max(0, $timeoutSeconds),
                'expires_at' => $this->deadline($timeoutSeconds),
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    public function start(string $runId, int $timeoutSeconds): bool
    {
        $run = $this->find($runId);

        return $this->newRunQuery()
            ->whereKey($runId)
            ->where('claim', Run::liveClaim($run->thread_id))
            ->whereNull('finished_at')
            ->update([
                'status' => RunStatus::Running,
                'timeout_seconds' => max(0, $timeoutSeconds),
                'expires_at' => $this->deadline($timeoutSeconds),
            ]) > 0;
    }

    /**
     * @param  list<array<string, mixed>>  $payloads
     */
    public function append(string $runId, array $payloads): int
    {
        return $this->newRunQuery()->getConnection()->transaction(function () use ($runId, $payloads): int {
            $run = $this->newRunQuery()->lockForUpdate()->find($runId)
                ?? throw RunNotFoundException::forRun($runId);

            if ($run->status->finished()) {
                throw RunNoLongerLiveException::finished($runId);
            }

            if (! $this->isLiveRunForThread($run)) {
                throw RunNoLongerLiveException::lostThread($runId);
            }

            if ($this->isStale($run) && $this->expire($run)) {
                throw RunNoLongerLiveException::expired($runId);
            }

            $sequence = $run->last_sequence;
            $now = Date::now();
            $rows = [];

            foreach ($payloads as $payload) {
                $rows[] = [
                    'run_id' => $runId,
                    'sequence' => ++$sequence,
                    'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                ];
            }

            $this->newRunEventQuery()->insert($rows);

            $run->forceFill(['last_sequence' => $sequence])->save();

            return $sequence;
        });
    }

    /**
     * @return array<int, array{sequence: int, payload: array<mixed>}>
     */
    public function read(string $runId, int $after, int $limit = 200): array
    {
        return $this->newRunEventQuery()
            ->where('run_id', $runId)
            ->where('sequence', '>', $after)
            ->orderBy('sequence')
            ->limit($limit)
            ->get()
            ->map(fn (RunEvent $event): array => ['sequence' => $event->sequence, 'payload' => $event->payload])
            ->all();
    }

    public function lastSequence(string $runId): int
    {
        return $this->find($runId)->last_sequence;
    }

    public function status(string $runId): RunStatus
    {
        $run = $this->find($runId);

        return $this->isStale($run) && $this->expire($run) ? RunStatus::Failed : $run->status;
    }

    public function finish(string $runId, RunStatus $status): void
    {
        if (! $status->finished()) {
            throw new InvalidArgumentException("Run status [{$status->value}] does not finish a run.");
        }

        $this->newRunQuery()->whereKey($runId)->whereNull('finished_at')->update([
            'status' => $status,
            'claim' => Run::finishedClaim($runId),
            'finished_at' => Date::now(),
        ]);
    }

    public function liveRun(Thread $thread): ?RunState
    {
        $threadRow = $this->findThreadRow($thread);

        if (! $threadRow instanceof ThreadModel) {
            return null;
        }

        $this->expireStaleRuns($threadRow->id);

        $run = $this->newRunQuery()->where('claim', Run::liveClaim($threadRow->id))->first();

        return $run === null ? null : $this->state($run);
    }

    public function findRun(Thread $thread, string $runId): ?RunState
    {
        $threadRow = $this->findThreadRow($thread);

        if (! $threadRow instanceof ThreadModel) {
            return null;
        }

        $run = $this->newRunQuery()->whereKey($runId)->where('thread_id', $threadRow->id)->first();

        return $run === null ? null : $this->state($run);
    }

    public function lastInterruptedRun(Thread $thread): ?RunState
    {
        $threadRow = $this->findThreadRow($thread);

        if (! $threadRow instanceof ThreadModel) {
            return null;
        }

        $run = $this->newRunQuery()
            ->where('thread_id', $threadRow->id)
            ->whereIn('status', [RunStatus::Cancelled, RunStatus::Failed])
            ->whereHas('events')
            ->orderByDesc('id')
            ->first();

        return $run === null ? null : $this->state($run);
    }

    /**
     * @return Generator<int, array{sequence: int, payload: array<mixed>}, mixed, array{reason: 'finished'|'idle', lastSequence: int}>
     */
    public function follow(string $runId, int $after, int $pollMilliseconds, int $idleMilliseconds): Generator
    {
        $silentSince = Date::now()->getPreciseTimestamp(3);

        while (true) {
            $finished = $this->status($runId)->finished();
            $events = $this->read($runId, $after);

            foreach ($events as $event) {
                $after = $event['sequence'];

                yield $event;
            }

            if ($events !== []) {
                $silentSince = Date::now()->getPreciseTimestamp(3);

                continue;
            }

            if ($finished) {
                return ['reason' => 'finished', 'lastSequence' => $this->lastSequence($runId)];
            }

            if (Date::now()->getPreciseTimestamp(3) - $silentSince >= $idleMilliseconds) {
                return ['reason' => 'idle', 'lastSequence' => $this->lastSequence($runId)];
            }

            Sleep::for($pollMilliseconds)->milliseconds();
        }
    }

    /**
     * @return Builder<Run>
     */
    protected function newRunQuery(): Builder
    {
        return ConverseManager::runModel()::query();
    }

    /**
     * @return Builder<RunEvent>
     */
    protected function newRunEventQuery(): Builder
    {
        return ConverseManager::runEventModel()::query();
    }

    /**
     * @return Builder<ThreadModel>
     */
    protected function newThreadQuery(): Builder
    {
        return ConverseManager::threadModel()::query();
    }

    protected function threadRow(Thread $thread): ThreadModel
    {
        return $this->newThreadQuery()->firstOrCreate(
            $this->threadAttributes($thread),
            ['type' => ThreadType::fromDirectMessage($thread->isDirectMessage())],
        );
    }

    protected function findThreadRow(Thread $thread): ?ThreadModel
    {
        return $this->newThreadQuery()->where($this->threadAttributes($thread))->first();
    }

    /**
     * @return array{bot: string, connection: string, external_id: string}
     */
    protected function threadAttributes(Thread $thread): array
    {
        return [
            'bot' => $thread->bot() ?? '',
            'connection' => $thread->connection(),
            'external_id' => $thread->externalId(),
        ];
    }

    protected function state(Run $run): RunState
    {
        return new RunState($run->id, $run->status, $run->last_sequence, $run->stream_version);
    }

    protected function find(string $runId): Run
    {
        return $this->newRunQuery()->find($runId) ?? throw RunNotFoundException::forRun($runId);
    }

    protected function isLiveRunForThread(Run $run): bool
    {
        return $run->claim === Run::liveClaim($run->thread_id);
    }

    protected function isStale(Run $run): bool
    {
        return ! $run->status->finished() && $run->timeout_seconds > 0 && $run->expires_at->isPast();
    }

    protected function expireStaleRuns(int $threadId): void
    {
        $this->newRunQuery()->stale()->where('thread_id', $threadId)->get()->each(function (Run $run): void {
            $this->expire($run);
        });
    }

    protected function expire(Run $run): bool
    {
        return $this->newRunQuery()->stale()->whereKey($run->id)->update([
            'status' => RunStatus::Failed,
            'claim' => Run::finishedClaim($run->id),
            'finished_at' => Date::now(),
        ]) > 0;
    }

    protected function deadline(int $seconds): DateTimeInterface
    {
        return Date::now()->addSeconds(max(0, $seconds));
    }
}
