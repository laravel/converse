<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Laravel\Converse\Exceptions\ConverseException;

class WebChatOptions
{
    /**
     * @param  list<string>  $middleware
     * @param  'auto'|'after_response'|'queued'  $execution
     */
    public function __construct(
        protected array $middleware = ['web', 'auth'],
        protected string $execution = 'auto',
        protected int $runTimeoutSeconds = 600,
        protected int $idleTimeoutSeconds = 30,
        protected int $pollMilliseconds = 100,
        protected int $heartbeatSeconds = 2,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): static
    {
        $defaults = new static;

        $middleware = (array) ($config['middleware'] ?? $defaults->middleware);

        return new static(
            middleware: array_values(array_map(strval(...), $middleware)),
            execution: static::execution((string) ($config['execution'] ?? $defaults->execution)),
            runTimeoutSeconds: (int) ($config['run_timeout'] ?? $defaults->runTimeoutSeconds),
            idleTimeoutSeconds: (int) ($config['idle_timeout'] ?? $defaults->idleTimeoutSeconds),
            pollMilliseconds: (int) ($config['poll_milliseconds'] ?? $defaults->pollMilliseconds),
            heartbeatSeconds: (int) ($config['heartbeat'] ?? $defaults->heartbeatSeconds),
        );
    }

    /**
     * @return 'auto'|'after_response'|'queued'
     */
    protected static function execution(string $execution): string
    {
        return match ($execution) {
            'auto', 'after_response', 'queued' => $execution,
            default => throw new ConverseException("Web execution [{$execution}] is not one of [auto], [after_response] or [queued]."),
        };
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

    public function runsTurnsAfterResponse(): bool
    {
        return match ($this->execution) {
            'after_response' => true,
            'queued' => false,
            'auto' => ! isset($_SERVER['LARAVEL_OCTANE']),
        };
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
        if ($this->runsTurnsAfterResponse()) {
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
