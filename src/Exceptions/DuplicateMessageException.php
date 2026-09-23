<?php

declare(strict_types=1);

namespace Laravel\Converse\Exceptions;

use Illuminate\Http\JsonResponse;

class DuplicateMessageException extends ConverseException
{
    public static function forMessage(?string $messageId): static
    {
        return new static("Message [{$messageId}] was already sent.");
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['message' => 'This message was already sent.', 'runId' => null, 'lastSequence' => -1], 409, ['Cache-Control' => 'no-store']);
    }
}
