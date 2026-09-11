<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Laravel\Ai\Responses\Data;
use Laravel\Ai\Responses\Data\UrlCitation;
use Laravel\Ai\Streaming\Events\Citation;
use Laravel\Ai\Streaming\Events\Error;
use Laravel\Ai\Streaming\Events\ProviderToolEvent;
use Laravel\Ai\Streaming\Events\ReasoningDelta;
use Laravel\Ai\Streaming\Events\ReasoningEnd;
use Laravel\Ai\Streaming\Events\ReasoningStart;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\StreamEvent;
use Laravel\Ai\Streaming\Events\StreamStart;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\TextEnd;
use Laravel\Ai\Streaming\Events\TextStart;
use Laravel\Ai\Streaming\Events\ToolCall;
use Laravel\Ai\Streaming\Events\ToolResult;

class StreamedEvents
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public static function parts(StreamEvent $event): array
    {
        return match (true) {
            $event instanceof StreamStart => [[
                'type' => 'STEP_STARTED',
                'provider' => $event->provider,
                'model' => $event->model,
            ]],
            $event instanceof StreamEnd => [[
                'type' => 'STEP_FINISHED',
                'finishReason' => $event->reason,
                'usage' => [
                    'inputTokens' => $event->usage->promptTokens,
                    'outputTokens' => $event->usage->completionTokens,
                    'totalTokens' => $event->usage->promptTokens + $event->usage->completionTokens,
                    'reasoningTokens' => $event->usage->reasoningTokens,
                    'cachedInputTokens' => $event->usage->cacheReadInputTokens,
                ],
            ]],
            $event instanceof TextStart => [[
                'type' => 'TEXT_MESSAGE_START',
                'messageId' => $event->messageId,
                'role' => 'assistant',
            ]],
            $event instanceof TextDelta => [[
                'type' => 'TEXT_MESSAGE_CONTENT',
                'messageId' => $event->messageId,
                'delta' => $event->delta,
            ]],
            $event instanceof TextEnd => [[
                'type' => 'TEXT_MESSAGE_END',
                'messageId' => $event->messageId,
            ]],
            $event instanceof ReasoningStart => [
                ['type' => 'REASONING_START', 'messageId' => $event->reasoningId],
                ['type' => 'REASONING_MESSAGE_START', 'messageId' => $event->reasoningId, 'role' => 'reasoning'],
            ],
            $event instanceof ReasoningDelta => [[
                'type' => 'REASONING_MESSAGE_CONTENT',
                'messageId' => $event->reasoningId,
                'delta' => $event->delta,
            ]],
            $event instanceof ReasoningEnd => [
                ['type' => 'REASONING_MESSAGE_END', 'messageId' => $event->reasoningId],
                ['type' => 'REASONING_END', 'messageId' => $event->reasoningId],
            ],
            $event instanceof ToolCall => static::toolCall($event->toolCall),
            $event instanceof ToolResult => [static::toolResult($event)],
            $event instanceof Error => [[
                'type' => 'RUN_ERROR',
                'message' => $event->message,
                'code' => $event->type,
            ]],
            $event instanceof Citation => static::citation($event),
            $event instanceof ProviderToolEvent => [[
                'type' => 'CUSTOM',
                'name' => 'provider-tool',
                'value' => [
                    'provider' => $event->provider,
                    'itemId' => $event->itemId,
                    'type' => $event->type,
                    'data' => $event->data,
                    'status' => $event->status,
                ],
            ]],
            default => [],
        };
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected static function toolCall(Data\ToolCall $call): array
    {
        return [
            ['type' => 'TOOL_CALL_START', 'toolCallId' => $call->id, 'toolCallName' => $call->name],
            ['type' => 'TOOL_CALL_ARGS', 'toolCallId' => $call->id, 'delta' => static::json((object) $call->arguments)],
            ['type' => 'TOOL_CALL_END', 'toolCallId' => $call->id],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected static function toolResult(ToolResult $event): array
    {
        $content = static::content($event);

        return [
            'type' => 'TOOL_CALL_RESULT',
            'messageId' => $event->toolResult->resultId ?? $event->id,
            'toolCallId' => $event->toolResult->id,
            'content' => $content,
            'role' => 'tool',
            ...($event->successful ? [] : ['metadata' => array_filter([
                'error' => $content,
                'denied' => $event->denied ?: null,
            ], fn (mixed $value): bool => $value !== null)]),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected static function citation(Citation $event): array
    {
        return $event->citation instanceof UrlCitation ? [[
            'type' => 'CUSTOM',
            'name' => 'citation',
            'value' => array_filter([
                'url' => $event->citation->url,
                'title' => $event->citation->title,
            ], fn (mixed $value): bool => $value !== null),
        ]] : [];
    }

    protected static function content(ToolResult $event): string
    {
        if (! $event->successful) {
            return $event->error ?? 'The tool call failed.';
        }

        return is_string($event->toolResult->result)
            ? $event->toolResult->result
            : static::json($event->toolResult->result);
    }

    protected static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
