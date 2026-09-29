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
use Laravel\Converse\RunState;
use Laravel\Converse\Thread;

class WebChat
{
    public function __construct(
        protected BotRegistrar $registrar,
        protected ConversationStore $conversations,
        protected RunStore $runs,
        protected WebTranscript $transcript,
        protected Auth $auth,
    ) {}

    /**
     * @return array{threadId: string, resume: array{threadId: string, runId: string}|null, endpoint: string, streamEndpoint: string, messages: list<array<string, mixed>>, interrupts: list<array<string, mixed>>, transcriptPath: null, capabilities: array<string, bool>}
     */
    public function payload(Bot $bot, bool $new = false, ?string $connection = null): array
    {
        $user = $this->auth->guard()->user() ?? throw new AuthenticationException;

        $driver = $this->registrar->webConnection($bot->name(), $connection);

        $threadId = $this->threadId($bot, $driver, $user, $new);
        $thread = $driver->thread($user, $threadId, $bot->name());
        $state = $this->transcript->state($thread);

        return [
            'threadId' => $threadId,
            'resume' => $this->runToRejoin($thread),
            'endpoint' => $driver->url($bot),
            'streamEndpoint' => $driver->streamUrl($bot),
            'messages' => $state['messages'],
            'interrupts' => $state['interrupts'],
            'transcriptPath' => null,
            'capabilities' => $this->capabilities($bot),
        ];
    }

    /**
     * @return array<string, bool>
     */
    protected function capabilities(Bot $bot): array
    {
        if (! $bot instanceof AgentBot) {
            return ['streaming' => true];
        }

        return ['streaming' => true, 'approvals' => true];
    }

    /**
     * @return array{threadId: string, runId: string}|null
     */
    protected function runToRejoin(Thread $thread): ?array
    {
        $run = $this->runs->liveRun($thread) ?? $this->interruptedRun($thread);

        return $run instanceof RunState ? ['threadId' => (string) $thread->id(), 'runId' => $run->id()] : null;
    }

    protected function interruptedRun(Thread $thread): ?RunState
    {
        $run = $this->runs->lastInterruptedRun($thread);

        if (! $run instanceof RunState || $run->promptMessageId() === null) {
            return null;
        }

        return $run->promptMessageId() === $this->transcript->newestUserMessageId($thread) ? $run : null;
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
            return $this->currentHandlerThreadId($bot, $channel);
        }

        return $this->currentAgentThreadId($bot, $channel);
    }

    protected function currentHandlerThreadId(Bot $bot, Thread $channel): ?string
    {
        $newest = $this->conversations->messages($channel, 1)->first();

        return $newest?->thread()->id();
    }

    protected function currentAgentThreadId(Bot $bot, Thread $channel): ?string
    {
        $threads = collect($this->conversations->agentConversations($channel))
            ->keys()
            ->merge(Arr::wrap($this->currentHandlerThreadId($bot, $channel)))
            ->map(fn (int|string $id): Thread => $channel->withId((string) $id))
            ->all();

        return $this->runs->latestThread($threads)?->id();
    }
}
