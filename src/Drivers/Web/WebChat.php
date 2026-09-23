<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\ConversationStore as AiConversationStore;
use Laravel\Converse\Bot;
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
    ) {}

    /**
     * @return array{threadId: string, resume: array{threadId: string, runId: string}|null, endpoint: string, streamEndpoint: string, messages: list<array<string, mixed>>, interrupts: list<array<string, mixed>>, transcriptPath: null, capabilities: array<string, bool>}
     */
    public function payload(Bot $bot, bool $new = false, ?string $connection = null): array
    {
        $user = $this->auth->guard()->user() ?? throw new AuthenticationException;

        $driver = $this->driver($bot, $connection);

        [$conversation, $agentConversation] = $new ? [null, null] : $this->current($bot, $driver, $user);

        $state = $this->transcript->state($agentConversation);

        $threadId = $conversation ?? (string) Str::uuid7();

        return [
            'threadId' => $threadId,
            'resume' => $this->liveRun($driver->thread($user, $threadId, $bot->name()), $threadId),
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
    protected function liveRun(Thread $thread, string $threadId): ?array
    {
        $run = $this->runs->liveRun($thread);

        return $run instanceof RunState ? ['threadId' => $threadId, 'runId' => $run->id] : null;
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

    /**
     * @return array{string|null, string|null}
     */
    protected function current(Bot $bot, WebDriver $driver, Authenticatable $user): array
    {
        $channel = $driver->thread($user, null, $bot->name());

        [$type, $key] = $driver->participant($user);

        $latest = Container::getInstance()->make(AiConversationStore::class)->latestConversationId(
            $type, $key, $this->context->for($channel, fn (): string => $bot->agentClass(['thread' => $channel])),
        );

        $conversation = $latest === null ? false : array_search($latest, $this->conversations->agentConversations($bot->name(), $channel), true);

        return is_string($conversation) ? [$conversation, $latest] : [null, null];
    }
}
