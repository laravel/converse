<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Inertia\ProvidesInertiaProperty;
use Laravel\Converse\AgentBot;
use Laravel\Converse\Bot;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Models\Thread as ThreadModel;
use Laravel\Converse\Storage\Concerns\InteractsWithThreadRows;
use Laravel\Converse\Thread;

class WebChat
{
    use InteractsWithThreadRows;

    public function __construct(
        protected BotRegistrar $registrar,
        protected ConversationStore $conversations,
        protected RunStore $runs,
        protected WebThreadSnapshot $snapshots,
        protected WebTranscript $transcript,
        protected Request $request,
    ) {}

    public function for(Bot $bot, bool $new = false, ?string $connection = null): ChatProps
    {
        $driver = $this->registrar->webConnection($bot->name(), $connection);

        $owner = $this->owner($bot, $driver);

        return $this->props($bot, $driver, $driver->thread($owner, $this->threadId($bot, $driver, $owner, $new), $bot->name()));
    }

    public function forThread(Bot $bot, string $threadId, ?string $connection = null): ChatProps
    {
        $driver = $this->registrar->webConnection($bot->name(), $connection);

        $thread = $driver->thread($this->owner($bot, $driver), $threadId, $bot->name());

        abort_unless($this->hasHistory($thread), 404);

        return $this->props($bot, $driver, $thread);
    }

    /**
     * @return LazyCollection<int, Thread>
     */
    public function threads(Bot $bot, ?string $connection = null): LazyCollection
    {
        $driver = $this->registrar->webConnection($bot->name(), $connection);

        return $this->channelQuery($driver->thread($this->owner($bot, $driver), null, $bot->name()))
            ->where(fn (Builder $query): Builder => $query->whereNotNull('agent_conversation_id')->orHas('messages'))
            ->latest('updated_at')
            ->latest('id')
            ->cursor()
            ->map(fn (ThreadModel $thread): Thread => $thread->toThread());
    }

    protected function props(Bot $bot, WebDriver $driver, Thread $thread): ChatProps
    {
        if (! $this->rendersWithInertia()) {
            return new ChatProps($bot, $driver, $thread, $this->snapshots, $this->transcript);
        }

        return new InertiaChatProps($bot, $driver, $thread, $this->snapshots, $this->transcript);
    }

    protected function owner(Bot $bot, WebDriver $driver): string
    {
        return $driver->owner($this->request, $this->registrar->webUser($this->request, $driver), $bot) ?? throw new AuthenticationException;
    }

    protected function hasHistory(Thread $thread): bool
    {
        return $this->conversations->messages($thread, 1)->isNotEmpty() || $this->conversations->agentConversation($thread) !== null;
    }

    protected function rendersWithInertia(): bool
    {
        return interface_exists(ProvidesInertiaProperty::class);
    }

    protected function threadId(Bot $bot, WebDriver $driver, string $owner, bool $new): string
    {
        if ($new) {
            return (string) Str::uuid7();
        }

        return $this->currentThreadId($bot, $driver, $owner) ?? (string) Str::uuid7();
    }

    protected function currentThreadId(Bot $bot, WebDriver $driver, string $owner): ?string
    {
        $channel = $driver->thread($owner, null, $bot->name());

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
        return $this->runs->threadWithLatestRun($channel)?->id();
    }
}
