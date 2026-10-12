<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Laravel\Converse\Enums\WebExecution;
use Laravel\Converse\Exceptions\ConverseException;

class WebChatOptions
{
    /**
     * @param  list<string>  $middleware
     */
    public function __construct(
        protected array $middleware,
        protected WebExecution $execution,
        protected int $runTimeoutSeconds,
        protected int $idleTimeoutSeconds,
        protected int $pollMilliseconds,
        protected int $heartbeatSeconds,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): static
    {
        return new static(
            middleware: array_values(array_map(strval(...), (array) ($config['middleware'] ?? ['web', 'auth']))),
            execution: WebExecution::fromConfig($config),
            runTimeoutSeconds: (int) ($config['run_timeout'] ?? 600),
            idleTimeoutSeconds: (int) ($config['idle_timeout'] ?? 30),
            pollMilliseconds: (int) ($config['poll_milliseconds'] ?? 100),
            heartbeatSeconds: (int) ($config['heartbeat'] ?? 2),
        );
    }

    /**
     * @return list<string>
     */
    public function middleware(): array
    {
        return $this->middleware;
    }

    public function runTimeoutSeconds(): int
    {
        return $this->runTimeoutSeconds;
    }

    public function idleTimeoutSeconds(): int
    {
        return $this->idleTimeoutSeconds;
    }

    public function pollMilliseconds(): int
    {
        return max(1, $this->pollMilliseconds);
    }

    public function heartbeatMilliseconds(): int
    {
        return max(0, $this->heartbeatSeconds * 1000);
    }

    public function execution(): WebExecution
    {
        return $this->execution;
    }

    public function expirySeconds(): int
    {
        return $this->runTimeoutSeconds + $this->idleTimeoutSeconds;
    }

    public function followWindowMilliseconds(): int
    {
        return max(1, $this->idleTimeoutSeconds) * 1000;
    }

    public function assertQueueOutlastsTurn(): void
    {
        if ($this->execution() === WebExecution::AfterResponse) {
            return;
        }

        $connection = config('converse.queue.connection') ?? config('queue.default');
        $retryAfter = config("queue.connections.{$connection}.retry_after");

        if (! is_numeric($retryAfter) || (int) $retryAfter > $this->runTimeoutSeconds) {
            return;
        }

        throw new ConverseException("Queue connection [{$connection}] retries jobs after [{$retryAfter}] seconds, within a web turn's [{$this->runTimeoutSeconds}] second run timeout. Raise its [retry_after] above the run timeout.");
    }
}
