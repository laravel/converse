<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Concerns;

use Closure;
use Illuminate\Support\Collection;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Thread;

trait TracksDelivery
{
    /**
     * @param  Collection<int, Message>  $messages
     */
    protected function delivery(Thread $thread, Collection $messages): ?string
    {
        $delivery = data_get($this->conversations->meta($thread), 'agent_delivery');

        if (! is_array($delivery)
            || ! is_array($delivery['messages'] ?? null)
            || ! is_string($delivery['text'] ?? null)
            || $delivery['messages'] !== $this->messageKeys($messages)) {
            return null;
        }

        return $delivery['text'];
    }

    /**
     * @param  Collection<int, Message>  $messages
     * @return array<int, string>
     */
    protected function messageKeys(Collection $messages): array
    {
        return $messages
            ->map(fn (Message $message): string => $message->id() ?? "storage:{$message->storageId()}")
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @return Closure(StreamedAgentResponse, string): void
     */
    protected function rememberConversation(Thread $thread, ?bool &$delivered = null): Closure
    {
        return function (StreamedAgentResponse $response, string $text) use ($thread, &$delivered): void {
            $delivered = trim($text) !== '';

            if ($response->conversationId !== null) {
                $this->conversations->putAgentConversation($thread, $response->conversationId);
            }
        };
    }

    /**
     * @param  Collection<int, Message>  $messages
     * @return Closure(StreamedAgentResponse, string): void
     */
    protected function rememberDelivery(Thread $thread, Collection $messages): Closure
    {
        $remember = $this->rememberConversation($thread);

        return function (StreamedAgentResponse $response, string $text) use ($remember, $thread, $messages): void {
            $remember($response, $text);

            if (trim($text) !== '') {
                $this->conversations->putMeta($thread, 'agent_delivery', [
                    'messages' => $this->messageKeys($messages),
                    'text' => $text,
                ]);
            }
        };
    }
}
