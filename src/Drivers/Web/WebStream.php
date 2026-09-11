<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Illuminate\Support\Str;
use Laravel\Converse\Thread;

class WebStream
{
    protected ?string $open = null;

    protected ?string $delivered = null;

    protected ?string $streamed = null;

    protected int $step = 0;

    /** @var array<string, string> */
    protected array $provider = [];

    /** @var array<string, int> */
    protected array $usage = [];

    protected ?string $reason = null;

    /** @var array<int, array<string, mixed>> */
    protected array $interrupts = [];

    public function __construct(
        protected string $channel = '',
        protected string $threadId = '',
        protected string $runId = '',
    ) {}

    public function owns(Thread $thread): bool
    {
        return $this->channel !== '' && $this->channel === $thread->channel()->id();
    }

    public function runStarted(): void
    {
        $this->write(['type' => 'RUN_STARTED', 'threadId' => $this->threadId, 'runId' => $this->runId]);
    }

    public function runFinished(?string $userMessageId): void
    {
        $this->write(array_filter([
            'type' => 'RUN_FINISHED',
            'threadId' => $this->threadId,
            'runId' => $this->runId,
            'messageId' => $this->delivered,
            'userMessageId' => $userMessageId,
            'usage' => $this->usage === [] ? null : [$this->provider + $this->usage],
            'metadata' => $this->reason === null ? null : ['finishReason' => $this->reason],
            'outcome' => $this->interrupts === [] ? null : ['type' => 'interrupt', 'interrupts' => $this->interrupts],
        ], fn (mixed $value): bool => $value !== null));
    }

    public function runError(string $message): void
    {
        $this->write(['type' => 'RUN_ERROR', 'message' => $message]);
    }

    /**
     * @param  array<string, mixed>  $event
     */
    public function part(array $event): void
    {
        $event = $this->step($event);

        $id = $event['messageId'] ?? null;

        if (is_string($id) && in_array($event['type'] ?? null, ['TEXT_MESSAGE_START', 'TEXT_MESSAGE_CONTENT', 'TEXT_MESSAGE_END'], true)) {
            if ($this->open !== $id && $event['type'] !== 'TEXT_MESSAGE_START') {
                $this->start($id);
            }

            $this->streamed = $id;
            $this->open = $event['type'] === 'TEXT_MESSAGE_END' ? null : $id;
        }

        $this->write($event);
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    protected function step(array $event): array
    {
        if (($event['type'] ?? null) === 'STEP_STARTED') {
            $this->provider = array_filter([
                'provider' => $event['provider'] ?? null,
                'model' => $event['model'] ?? null,
            ], is_string(...)) + $this->provider;

            return ['type' => 'STEP_STARTED', 'stepName' => (string) ++$this->step];
        }

        if (($event['type'] ?? null) !== 'STEP_FINISHED') {
            return $event;
        }

        $this->reason = is_string($event['finishReason'] ?? null) ? $event['finishReason'] : $this->reason;

        foreach (is_array($event['usage'] ?? null) ? $event['usage'] : [] as $key => $value) {
            $this->usage[(string) $key] = ($this->usage[$key] ?? 0) + (is_int($value) ? $value : 0);
        }

        return ['type' => 'STEP_FINISHED', 'stepName' => (string) $this->step];
    }

    /**
     * @param  array<string, mixed>|null  $card
     */
    public function deliver(string $text, ?array $card = null): string
    {
        $id = $this->streamed;

        if ($id === null) {
            $id = $this->begin();
            $this->open = $id;

            $this->write(['type' => 'TEXT_MESSAGE_CONTENT', 'messageId' => $id, 'delta' => $text]);
        }

        if ($this->open !== null) {
            $this->write(['type' => 'TEXT_MESSAGE_END', 'messageId' => $this->open]);
        }

        if ($card !== null) {
            $this->custom('converse.card', ['messageId' => $id] + $card);
        }

        $this->open = null;
        $this->streamed = null;

        return $this->delivered = $id;
    }

    /**
     * @param  array<string, mixed>  $interrupt
     */
    public function interrupt(array $interrupt): void
    {
        $this->interrupts[] = $interrupt;
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public function custom(string $name, array $value): void
    {
        $this->write(['type' => 'CUSTOM', 'name' => $name, 'value' => $value]);
    }

    protected function begin(): string
    {
        $id = (string) Str::uuid();

        $this->start($id);

        return $id;
    }

    protected function start(string $id): void
    {
        $this->write(['type' => 'TEXT_MESSAGE_START', 'messageId' => $id, 'role' => 'assistant']);
    }

    protected function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function write(array $event): void
    {
        echo 'data: '.$this->json($event)."\n\n";

        if (ob_get_level() > 0) {
            ob_flush();
        }

        flush();
    }
}
