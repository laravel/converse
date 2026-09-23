<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

readonly class WebChatOptions
{
    /**
     * @param  list<string>  $middleware
     */
    public function __construct(
        public array $middleware = ['web', 'auth'],
        public string $execution = 'auto',
        public int $runTimeoutSeconds = 600,
        public int $idleTimeoutSeconds = 30,
        public int $pollMilliseconds = 100,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): static
    {
        $defaults = new static;

        return new static(
            middleware: array_values(array_map(strval(...), (array) ($config['middleware'] ?? $defaults->middleware))),
            execution: (string) ($config['execution'] ?? $defaults->execution),
            runTimeoutSeconds: (int) ($config['run_timeout'] ?? $defaults->runTimeoutSeconds),
            idleTimeoutSeconds: (int) ($config['idle_timeout'] ?? $defaults->idleTimeoutSeconds),
            pollMilliseconds: (int) ($config['poll_milliseconds'] ?? $defaults->pollMilliseconds),
        );
    }

    public function runsTurnsAfterResponse(): bool
    {
        return match ($this->execution) {
            'sync' => true,
            'queued' => false,
            default => ! isset($_SERVER['LARAVEL_OCTANE']),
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
}
