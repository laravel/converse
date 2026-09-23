<?php

declare(strict_types=1);

namespace Laravel\Converse\Storage;

use DateTimeInterface;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;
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
    public function claim(Thread $thread, string $runId, int $streamVersion, int $leaseSeconds, RunStatus $status = RunStatus::Running): bool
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
                'lease_seconds' => max(0, $leaseSeconds),
                'expires_at' => $this->leaseDeadline($leaseSeconds),
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    public function begin(string $runId): bool
    {
        $run = $this->find($runId);

        if ($run->status->finished() || ! $this->isLiveRunForThread($run)) {
            return false;
        }

        $run->forceFill([
            'status' => RunStatus::Running,
            'expires_at' => $this->leaseDeadline($run->lease_seconds),
        ])->save();

        return true;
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

            $run->forceFill([
                'last_sequence' => $sequence,
                'expires_at' => $this->leaseDeadline($run->lease_seconds),
            ])->save();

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
            ->map(fn (RunEvent $event): array => [
                'sequence' => $event->sequence,
                'payload' => (array) json_decode($event->payload, true, flags: JSON_THROW_ON_ERROR),
            ])
            ->values()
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

        $run = $threadRow instanceof ThreadModel ? $this->newRunQuery()->whereKey($runId)->where('thread_id', $threadRow->id)->first() : null;

        return $run === null ? null : $this->state($run);
    }

    /**
     * @return Generator<int, array{sequence: int, payload: array<mixed>}, mixed, array{reason: 'finished'|'idle', lastSequence: int}>
     */
    public function follow(string $runId, int $after, int $pollMilliseconds, int $idleMilliseconds): Generator
    {
        $silentSince = Date::now()->getPreciseTimestamp(3);

        while (true) {
            $events = $this->read($runId, $after);

            foreach ($events as $event) {
                $after = $event['sequence'];

                yield $event;
            }

            if ($events !== []) {
                $silentSince = Date::now()->getPreciseTimestamp(3);

                continue;
            }

            if ($this->status($runId)->finished()) {
                return ['reason' => 'finished', 'lastSequence' => $this->lastSequence($runId)];
            }

            if (Date::now()->getPreciseTimestamp(3) - $silentSince >= $idleMilliseconds) {
                return ['reason' => 'idle', 'lastSequence' => $this->lastSequence($runId)];
            }

            usleep($pollMilliseconds * 1000);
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
        return ! $run->status->finished() && $run->lease_seconds > 0 && $run->expires_at->isPast();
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

    protected function leaseDeadline(int $seconds): DateTimeInterface
    {
        return Date::now()->addSeconds(max(0, $seconds));
    }
}
