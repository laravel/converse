<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Inertia\ProvidesInertiaProperty;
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
        protected WebTranscript $transcript,
        protected Auth $auth,
    ) {}

    public function for(Bot $bot, bool $new = false, ?string $connection = null): ChatProps
    {
        $user = $this->auth->guard()->user() ?? throw new AuthenticationException;

        $driver = $this->registrar->webConnection($bot->name(), $connection);

        $thread = $driver->thread($user, $this->threadId($bot, $driver, $user, $new), $bot->name());

        if (! $this->rendersWithInertia()) {
            return new ChatProps($bot, $driver, $thread, $this->snapshots, $this->transcript);
        }

        return new InertiaChatProps($bot, $driver, $thread, $this->snapshots, $this->transcript);
    }

    protected function rendersWithInertia(): bool
    {
        return interface_exists(ProvidesInertiaProperty::class);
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

        return $this->runs->threadWithLatestRun($threads)?->id();
    }
}
