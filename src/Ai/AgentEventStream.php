<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Generator;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Protocols\AgentUserInteractionProtocol;
use Throwable;

class AgentEventStream extends AgentUserInteractionProtocol
{
    /**
     * @return Generator<int, array<string, mixed>>
     */
    public function events(StreamableAgentResponse $response): Generator
    {
        yield from $this->parts($response);
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    public function errorEvents(Throwable $exception): Generator
    {
        $this->exception = $exception;

        if ($this->errored) {
            return;
        }

        yield from $this->maskedErrorParts();
    }
}
