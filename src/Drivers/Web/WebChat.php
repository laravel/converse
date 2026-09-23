<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\ConversationStore as AiConversationStore;
use Laravel\Converse\Bot;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\RunState;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

class WebChat
{
    public function __construct(
        protected BotRegistrar $registrar,
        protected ConversationStore $conversations,
        protected RunStore $runs,
        protected WebTranscript $transcript,
        protected Auth $auth,
        protected ThreadContext $context,
        protected AiConversationStore $agentConversations,
    ) {}

    /**
     * @return array{threadId: string, resume: array{threadId: string, runId: string}|null, endpoint: string, streamEndpoint: string, messages: list<array<string, mixed>>, interrupts: list<array<string, mixed>>, transcriptPath: null, capabilities: array<string, bool>}
     */
    public function payload(Bot $bot, bool $new = false, ?string $connection = null): array
    {
        $user = $this->auth->guard()->user() ?? throw new AuthenticationException;

        $driver = $this->driver($bot, $connection);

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
            'capabilities' => ['streaming' => true],
        ];
    }

    /**
     * @return array{threadId: string, runId: string}|null
     */
    protected function runToRejoin(Thread $thread): ?array
    {
        $run = $this->runs->liveRun($thread) ?? $this->interruptedRun($thread);

        return $run instanceof RunState ? ['threadId' => (string) $thread->id(), 'runId' => $run->id] : null;
    }

    protected function interruptedRun(Thread $thread): ?RunState
    {
        $run = $this->runs->lastInterruptedRun($thread);

        if (! $run instanceof RunState) {
            return null;
        }

        $promptId = $this->promptId($run);

        return $promptId !== null && $promptId === $this->transcript->newestUserMessageId($thread) ? $run : null;
    }

    protected function promptId(RunState $run): ?string
    {
        $start = collect($this->runs->read($run->id, 0, 3))
            ->pluck('payload')
            ->first(fn (array $event): bool => ($event['type'] ?? null) === 'TEXT_MESSAGE_START' && ($event['role'] ?? null) === 'user');

        return is_array($start) && is_string($start['messageId'] ?? null) ? $start['messageId'] : null;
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

        if (! $bot->isAgentBot()) {
            $newest = $this->conversations->messages($channel, $bot->name(), 1)->first();

            return $newest instanceof Message ? $newest->thread()->id() : null;
        }

        [$type, $key] = $driver->participant($user);

        $latest = $this->agentConversations->latestConversationId(
            $type, $key, $this->context->for($channel, fn (): string => $bot->agentClass(['thread' => $channel])),
        );

        $conversation = $latest === null ? false : array_search($latest, $this->conversations->agentConversations($bot->name(), $channel), true);

        return is_string($conversation) ? $conversation : null;
    }

    protected function driver(Bot $bot, ?string $connection): WebDriver
    {
        $name = $connection ?? $bot->connectionNames()->first(
            fn (string $name): bool => $this->registrar->connection($name) instanceof WebDriver,
        );

        $driver = $name === null ? null : $this->registrar->connectionFor($bot->name(), $name);

        return $driver instanceof WebDriver
            ? $driver
            : throw new InvalidBotException("Bot [{$bot->name()}] has no web connection".($connection === null ? '.' : " named [{$connection}]."));
    }
}
