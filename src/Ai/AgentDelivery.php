<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

class AgentDelivery
{
    public const string META_KEY = 'agent_delivery';

    /**
     * @param  array<int, string>  $messages
     */
    public function __construct(protected array $messages, protected string $text) {}

    public static function fromMeta(mixed $meta): ?static
    {
        if (! is_array($meta) || ! is_array($meta['messages'] ?? null) || ! is_string($meta['text'] ?? null)) {
            return null;
        }

        return new static(array_values($meta['messages']), $meta['text']);
    }

    /**
     * @param  array<int, string>  $messages
     */
    public function matches(array $messages): bool
    {
        return $this->messages === $messages;
    }

    public function text(): string
    {
        return $this->text;
    }

    /**
     * @return array{messages: array<int, string>, text: string}
     */
    public function toArray(): array
    {
        return ['messages' => $this->messages, 'text' => $this->text];
    }
}
