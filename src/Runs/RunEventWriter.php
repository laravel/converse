<?php

declare(strict_types=1);

namespace Laravel\Converse\Runs;

use Closure;
use Illuminate\Support\Facades\Date;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Exceptions\RunNoLongerLiveException;

class RunEventWriter
{
    /**
     * @var array<int, string>
     */
    protected const array BATCHED_EVENTS = ['TEXT_MESSAGE_CONTENT', 'REASONING_MESSAGE_CONTENT', 'TOOL_CALL_ARGS'];

    protected const int MAX_BATCH_EVENTS = 32;

    protected const int MAX_BATCH_BYTES = 32768;

    /** @var list<array<string, mixed>> */
    protected array $batch = [];

    protected int $batchBytes = 0;

    protected float $batchStartedAt = 0;

    protected bool $started = false;

    protected bool $ended = false;

    public function __construct(
        protected RunStore $runs,
        protected string $threadId,
        protected string $runId,
        protected int $leaseSeconds,
        protected ?Closure $onWrite = null,
    ) {}

    /**
     * @param  array<string, mixed>  $event
     */
    public function write(array $event): void
    {
        $type = $event['type'] ?? null;

        if ($this->onWrite instanceof Closure) {
            ($this->onWrite)($event);
        }

        $this->started = $this->started || $type === 'RUN_STARTED';
        $this->ended = $this->ended || in_array($type, ['RUN_FINISHED', 'RUN_ERROR'], true);

        if ($this->batch === []) {
            $this->batchStartedAt = Date::now()->getPreciseTimestamp(3);
        }

        $this->batch[] = $event;
        $this->batchBytes += is_string($event['delta'] ?? null) ? strlen($event['delta']) : 0;

        if (! in_array($type, static::BATCHED_EVENTS, true) || $this->batchIsFull()) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        if ($this->batch === []) {
            return;
        }

        $events = $this->batch;

        $this->batch = [];
        $this->batchBytes = 0;

        $this->runs->append($this->runId, $events);
    }

    public function fail(): void
    {
        try {
            $this->writeError();

            $this->flush();
        } catch (RunNoLongerLiveException) {
            //
        }
    }

    protected function writeError(): void
    {
        if ($this->ended) {
            return;
        }

        if (! $this->started) {
            $this->write(['type' => 'RUN_STARTED', 'threadId' => $this->threadId, 'runId' => $this->runId]);
        }

        $this->write(['type' => 'RUN_ERROR', 'message' => 'An error occurred.']);
    }

    protected function batchIsFull(): bool
    {
        return count($this->batch) >= static::MAX_BATCH_EVENTS
            || $this->batchBytes >= static::MAX_BATCH_BYTES
            || $this->batchAgeIsOverLeaseShare();
    }

    protected function batchAgeIsOverLeaseShare(): bool
    {
        return $this->leaseSeconds > 0 && Date::now()->getPreciseTimestamp(3) - $this->batchStartedAt >= $this->leaseSeconds * 250;
    }
}
