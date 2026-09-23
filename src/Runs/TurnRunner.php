<?php

declare(strict_types=1);

namespace Laravel\Converse\Runs;

use Closure;
use Laravel\Ai\Exceptions\StreamErrorException;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Contracts\Turn;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Exceptions\RunNoLongerLiveException;
use Throwable;

class TurnRunner
{
    public function __construct(protected RunStore $runs) {}

    public function begin(Turn $turn, string $runId): int
    {
        return $this->runs->append($runId, $turn->begin());
    }

    /**
     * @param  (Closure(array<string, mixed>): void)|null  $onWrite
     */
    public function run(Turn $turn, string $threadId, string $runId, int $leaseSeconds, ?Closure $onWrite = null): RunStatus
    {
        $events = new RunEventWriter($this->runs, $threadId, $runId, $leaseSeconds, $onWrite);

        try {
            $turn->run($events);

            $events->flush();

            $status = RunStatus::Completed;
        } catch (RunNoLongerLiveException) {
            return RunStatus::Failed;
        } catch (Throwable $exception) {
            if (! $exception instanceof StreamErrorException) {
                report($exception);
            }

            $events->fail();

            $status = RunStatus::Failed;
        }

        $this->runs->finish($runId, $status);

        return $status;
    }
}
