<?php

declare(strict_types=1);

namespace Laravel\Converse\Storage\Concerns;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Date;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Enums\MessageRole;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\Thread;

trait StoresThreadState
{
    public function subscribe(Thread $thread): void
    {
        $this->threadRow($thread, create: true)->forceFill(['subscribed_at' => Date::now()])->save();
    }

    public function unsubscribe(Thread $thread): void
    {
        $this->threadRow($thread)?->forceFill(['subscribed_at' => null])->save();

        if ($thread->bot() !== null) {
            $this->threadRow($thread->withBot(null))?->forceFill(['subscribed_at' => null])->save();
        }
    }

    public function isSubscribed(Thread $thread): bool
    {
        return ConverseManager::threadModel()::query()
            ->where(Arr::except($this->threadAttributes($thread), 'bot'))
            ->whereIn('bot', array_unique([$thread->bot() ?? '', '']))
            ->whereNotNull('subscribed_at')
            ->exists();
    }

    public function wasStartedByBot(Thread $thread): bool
    {
        if ($thread->bot() === null || $thread->id() === null) {
            return false;
        }

        $threadRow = ConverseManager::threadModel()::query()
            ->where($this->threadAttributes($thread->forChannel()))
            ->first();

        return $threadRow instanceof ThreadModel && $threadRow->messages()
            ->where('external_id', $thread->id())
            ->where('role', MessageRole::Bot)
            ->exists();
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(Thread $thread): array
    {
        $meta = $this->ownMeta($thread);

        if ($thread->bot() === null) {
            return $meta;
        }

        return array_filter([...$this->ownMeta($thread->withBot(null)), ...$meta], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    protected function ownMeta(Thread $thread): array
    {
        $meta = $this->threadRow($thread)?->meta;

        return is_array($meta) ? $meta : [];
    }

    public function putMeta(Thread $thread, string $name, mixed $value): void
    {
        $this->coordinator->withMetaLock($thread, function () use ($thread, $name, $value): void {
            $meta = $this->ownMeta($thread);

            $meta[$name] = $value;

            $this->threadRow($thread, create: true)->forceFill(['meta' => $meta])->save();
        });
    }

    public function forgetMeta(Thread $thread, string $name): void
    {
        $this->coordinator->withMetaLock($thread, function () use ($thread, $name): void {
            $meta = $this->ownMeta($thread);

            unset($meta[$name]);

            if ($thread->bot() !== null && array_key_exists($name, $this->ownMeta($thread->withBot(null)))) {
                $meta[$name] = null;
            }

            $this->threadRow($thread, create: true)->forceFill(['meta' => $meta])->save();
        });
    }

    public function agentConversation(Thread $thread): ?string
    {
        $conversationId = $this->threadRow($thread)?->agent_conversation_id;

        return is_string($conversationId) ? $conversationId : null;
    }

    public function putAgentConversation(Thread $thread, string $conversationId): void
    {
        $this->threadRow($thread, create: true)
            ->forceFill(['agent_conversation_id' => $conversationId])
            ->save();
    }
}
