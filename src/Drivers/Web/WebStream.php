<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Illuminate\Support\Str;
use Laravel\Converse\Thread;

class WebStream
{
    protected ?string $open = null;

    protected ?string $delivered = null;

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
            'outcome' => $this->interrupts === [] ? null : ['type' => 'interrupt', 'interrupts' => $this->interrupts],
        ], fn (mixed $value): bool => $value !== null));
    }

    public function runError(string $message): void
    {
        $this->write(['type' => 'RUN_ERROR', 'message' => $message]);
    }

    public function delta(string $delta): void
    {
        $this->write(['type' => 'TEXT_MESSAGE_CONTENT', 'messageId' => $this->open ??= $this->begin(), 'delta' => $delta]);
    }

    /**
     * @param  array<string, mixed>|null  $card
     */
    public function deliver(string $text, ?array $card = null): string
    {
        $streamed = $this->open !== null;
        $id = $this->open ?? $this->begin();

        if (! $streamed) {
            $this->write(['type' => 'TEXT_MESSAGE_CONTENT', 'messageId' => $id, 'delta' => $text]);
        }

        $this->write(['type' => 'TEXT_MESSAGE_END', 'messageId' => $id]);

        if ($card !== null) {
            $this->custom('converse.card', ['messageId' => $id] + $card);
        }

        $this->open = null;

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

        $this->write(['type' => 'TEXT_MESSAGE_START', 'messageId' => $id, 'role' => 'assistant']);

        return $id;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function write(array $event): void
    {
        echo 'data: '.json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n\n";

        if (ob_get_level() > 0) {
            ob_flush();
        }

        flush();
    }
}
