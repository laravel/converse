<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Laravel\Converse\AgentBot;
use Laravel\Converse\Bot;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Thread;

class WebChat
{
    public function __construct(
        protected BotRegistrar $registrar,
        protected ConversationStore $conversations,
        protected RunStore $runs,
        protected WebThreadSnapshot $snapshots,
        protected Auth $auth,
    ) {}

    /**
     * @return array{threadId: string, offset: int, endpoint: string, streamEndpoint: string, messages: list<array<string, mixed>>, interrupts: list<array<string, mixed>>, transcriptPath: null, capabilities: array<string, bool>}
     */
    public function payload(Bot $bot, bool $new = false, ?string $connection = null): array
    {
        $user = $this->auth->guard()->user() ?? throw new AuthenticationException;

        $driver = $this->registrar->webConnection($bot->name(), $connection);

        $threadId = $this->threadId($bot, $driver, $user, $new);
        $thread = $driver->thread($user, $threadId, $bot->name());
        $snapshot = $this->snapshots->for($thread);

        return [
            'threadId' => $threadId,
            'offset' => $snapshot['offset'],
            'endpoint' => $driver->url($bot),
            'streamEndpoint' => $driver->streamUrl($bot),
            'messages' => $snapshot['messages'],
            'interrupts' => $snapshot['interrupts'],
            'transcriptPath' => null,
            'capabilities' => $bot instanceof AgentBot ? ['streaming' => true, 'approvals' => true, 'retry' => true] : ['streaming' => true],
        ];
    }

    protected function threadId(Bot $bot, WebDriver $driver, Authenticatable $user, bool $new): string
    {
        if ($new) {
            return (string) Str::uuid7();
        }

        return $this->currentThreadId($bot, $driver, $user) ?? (string) Str::uuid7();
    }

    protected function currentThreadId(Bot $bot, WebDriver $driver, Authenticatable $user): ?string
    {
        $channel = $driver->thread($user, null, $bot->name());

        if (! $bot instanceof AgentBot) {
            return $this->currentHandlerThreadId($channel);
        }

        return $this->currentAgentThreadId($channel);
    }

    protected function currentHandlerThreadId(Thread $channel): ?string
    {
        $newest = $this->conversations->messages($channel, 1)->first();

        return $newest?->thread()->id();
    }

    protected function currentAgentThreadId(Thread $channel): ?string
    {
        $threads = collect($this->conversations->agentConversations($channel))
            ->keys()
            ->merge(Arr::wrap($this->currentHandlerThreadId($channel)))
            ->map(fn (int|string $id): Thread => $channel->withId((string) $id))
            ->all();

        return $this->runs->latestThread($threads)?->id();
    }
}
