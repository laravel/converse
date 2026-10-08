<?php

declare(strict_types=1);

namespace Laravel\Converse\Exceptions;

use Illuminate\Http\JsonResponse;

class DuplicateMessageException extends ConverseException
{
    protected ?string $threadId = null;

    protected int $offset = -1;

    public static function forMessage(?string $messageId): static
    {
        return new static("Message [{$messageId}] was already sent.");
    }

    public function withThread(string $threadId, int $offset): static
    {
        $exception = new static($this->getMessage(), previous: $this);

        $exception->threadId = $threadId;
        $exception->offset = $offset;

        return $exception;
    }

    public function render(): JsonResponse
    {
        return new JsonResponse([
            'message' => 'This message was already sent.',
            'threadId' => $this->threadId,
            'runId' => null,
            'offset' => $this->offset,
        ], 409, ['Cache-Control' => 'no-store']);
    }
}
