<?php

declare(strict_types=1);

namespace Laravel\Converse\Storage;

use Closure;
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
use Laravel\Converse\Runs\TurnEvents;
use Laravel\Converse\RunState;
use Laravel\Converse\Thread;

class DatabaseRunStore implements RunStore
{
    public function claim(Thread $thread, string $runId, int $timeoutSeconds): bool
    {
        $threadRow = $this->threadRow($thread);

        $this->expireStaleRuns($threadRow->id);

        try {
            $this->newRunQuery()->create([
                'id' => $runId,
                'thread_id' => $threadRow->id,
                'thread_lock' => Run::threadLockFor($threadRow->id),
                'status' => RunStatus::Queued,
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
        if ($this->expireIfStale($this->find($runId))) {
            return false;
        }

        return $this->newRunQuery()
            ->whereKey($runId)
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
        return $this->withLiveRun($runId, fn (Run $run): int => $this->insertEvents($run, $payloads));
    }

    /**
     * @param  list<array<string, mixed>>  $payloads
     */
    public function appendPrompt(string $runId, ?string $messageId, array $payloads): int
    {
        return $this->withLiveRun($runId, function (Run $run) use ($messageId, $payloads): int {
            $run->forceFill(['prompt_message_id' => $messageId]);

            return $this->insertEvents($run, $payloads);
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function cancel(string $runId, array $payload): bool
    {
        try {
            return $this->withLiveRun($runId, function (Run $run) use ($payload): bool {
                $this->insertEvents($run, [$payload]);

                $this->finish($run->id, RunStatus::Cancelled);

                return true;
            });
        } catch (RunNoLongerLiveException) {
            return false;
        }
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

        if ($this->expireIfStale($run)) {
            return RunStatus::Failed;
        }

        return $run->status;
    }

    public function finish(string $runId, RunStatus $status): void
    {
        if (! $status->finished()) {
            throw new InvalidArgumentException("Run status [{$status->value}] does not finish a run.");
        }

        $this->newRunQuery()->whereKey($runId)->whereNull('finished_at')->update($this->finishedAttributes($runId, $status));
    }

    public function liveRun(Thread $thread): ?RunState
    {
        $threadRow = $this->findThreadRow($thread);

        if (! $threadRow instanceof ThreadModel) {
            return null;
        }

        $this->expireStaleRuns($threadRow->id);

        return $this->state($this->newRunQuery()->where('thread_lock', Run::threadLockFor($threadRow->id))->first());
    }

    public function findRun(Thread $thread, string $runId): ?RunState
    {
        $threadRow = $this->findThreadRow($thread);

        if (! $threadRow instanceof ThreadModel) {
            return null;
        }

        return $this->state($this->newRunQuery()->whereKey($runId)->where('thread_id', $threadRow->id)->first());
    }

    public function lastInterruptedRun(Thread $thread): ?RunState
    {
        $threadRow = $this->findThreadRow($thread);

        if (! $threadRow instanceof ThreadModel) {
            return null;
        }

        return $this->state($this->newRunQuery()
            ->where('thread_id', $threadRow->id)
            ->whereIn('status', [RunStatus::Cancelled, RunStatus::Failed])
            ->whereHas('events')
            ->orderByDesc('id')
            ->first());
    }

    /**
     * @param  array<int, Thread>  $threads
     */
    public function latestThread(array $threads): ?Thread
    {
        $threads = collect($threads)->keyBy(fn (Thread $thread): string => $thread->externalId());
        $first = $threads->first();

        if (! $first instanceof Thread) {
            return null;
        }

        $run = $this->newRunQuery()
            ->with('thread')
            ->whereHas('thread', fn (Builder $query): Builder => $query
                ->where('bot', $first->bot() ?? '')
                ->where('connection', $first->connection())
                ->whereIn('external_id', $threads->keys()))
            ->orderByDesc('id')
            ->first();

        return $run instanceof Run ? $threads->get($run->thread->external_id) : null;
    }

    /**
     * @return Generator<int, array{sequence: int, payload: array<mixed>}, mixed, array{reason: 'finished'}|array{reason: 'idle', lastSequence: int}>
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
                return ['reason' => 'finished'];
            }

            if (Date::now()->getPreciseTimestamp(3) - $silentSince >= $idleMilliseconds) {
                return ['reason' => 'idle', 'lastSequence' => $this->lastSequence($runId)];
            }

            Sleep::for($pollMilliseconds)->milliseconds();
        }
    }

    /**
     * @template TResult
     *
     * @param  Closure(Run): TResult  $callback
     * @return TResult
     *
     * @throws RunNoLongerLiveException
     * @throws RunNotFoundException
     */
    protected function withLiveRun(string $runId, Closure $callback): mixed
    {
        return $this->newRunQuery()->getConnection()->transaction(function () use ($runId, $callback): mixed {
            $run = $this->newRunQuery()->lockForUpdate()->find($runId) ?? throw RunNotFoundException::forRun($runId);

            $this->assertLive($run);

            return $callback($run);
        });
    }

    protected function assertLive(Run $run): void
    {
        if ($run->status->finished()) {
            throw RunNoLongerLiveException::finished($run->id);
        }

        if ($run->isStale()) {
            throw RunNoLongerLiveException::expired($run->id);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $payloads
     */
    protected function insertEvents(Run $run, array $payloads): int
    {
        $sequence = $run->last_sequence;
        $now = Date::now();
        $rows = [];

        foreach ($payloads as $payload) {
            $rows[] = [
                'run_id' => $run->id,
                'sequence' => ++$sequence,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ];
        }

        $this->newRunEventQuery()->insert($rows);

        $run->forceFill(['last_sequence' => $sequence])->save();

        return $sequence;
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

    protected function state(?Run $run): ?RunState
    {
        if (! $run instanceof Run) {
            return null;
        }

        return new RunState($run->id, $run->last_sequence, $run->prompt_message_id);
    }

    protected function find(string $runId): Run
    {
        return $this->newRunQuery()->find($runId) ?? throw RunNotFoundException::forRun($runId);
    }

    protected function expireStaleRuns(int $threadId): void
    {
        $this->newRunQuery()->stale()->where('thread_id', $threadId)->get()->each(function (Run $run): void {
            $this->expireIfStale($run);
        });
    }

    protected function expireIfStale(Run $run): bool
    {
        if (! $run->isStale()) {
            return false;
        }

        return $this->newRunQuery()->getConnection()->transaction(function () use ($run): bool {
            $stale = $this->newRunQuery()->stale()->lockForUpdate()->find($run->id);

            if (! $stale instanceof Run) {
                return false;
            }

            $this->failExpired($stale);

            return true;
        });
    }

    protected function failExpired(Run $run): void
    {
        $this->insertEvents($run, [TurnEvents::error()]);

        $this->finish($run->id, RunStatus::Failed);
    }

    /**
     * @return array<string, mixed>
     */
    protected function finishedAttributes(string $runId, RunStatus $status): array
    {
        return [
            'status' => $status,
            'thread_lock' => Run::releasedLockFor($runId),
            'finished_at' => Date::now(),
        ];
    }

    protected function deadline(int $seconds): DateTimeInterface
    {
        return Date::now()->addSeconds(max(0, $seconds));
    }
}
