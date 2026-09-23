<?php

declare(strict_types=1);

namespace Laravel\Converse\Runs;

class TurnEvents
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function message(string $messageId, string $role, string $content): array
    {
        return [
            ['type' => 'TEXT_MESSAGE_START', 'messageId' => $messageId, 'role' => $role],
            ['type' => 'TEXT_MESSAGE_CONTENT', 'messageId' => $messageId, 'delta' => $content],
            ['type' => 'TEXT_MESSAGE_END', 'messageId' => $messageId],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function error(): array
    {
        return ['type' => 'RUN_ERROR', 'message' => 'An error occurred.'];
    }

    /**
     * @return array<string, mixed>
     */
    public static function cancelled(string $threadId, string $runId): array
    {
        return ['type' => 'RUN_CANCELLED', 'threadId' => $threadId, 'runId' => $runId];
    }
}
