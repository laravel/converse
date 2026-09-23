<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Support\Str;
use Laravel\Ai\AgentUserInteraction\AgentUserInteraction;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Converse\Bot;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Exceptions\InvalidBotException;

class WebChat
{
    protected const int MAX_MESSAGES = 50;

    public function __construct(
        protected BotRegistrar $registrar,
        protected ConversationStore $conversations,
        protected Auth $auth,
    ) {}

    /**
     * @return array{threadId: string, endpoint: string, messages: list<array<string, mixed>>, interrupts: list<array<string, mixed>>, transcriptPath: null, capabilities: array<string, bool>}
     */
    public function payload(Bot $bot, bool $new = false, ?string $connection = null): array
    {
        $user = $this->auth->guard()->user() ?? throw new AuthenticationException;

        $driver = $this->driver($bot, $connection);

        [$conversation, $agentConversation] = $new ? [null, null] : $this->current($bot, $driver, $user);

        $state = AgentUserInteraction::toClientState($this->messages($agentConversation));

        return [
            'threadId' => $conversation ?? (string) Str::uuid7(),
            'endpoint' => route("converse.{$driver->connection()}.send", ['bot' => $bot->name()], false),
            'messages' => $state['messages'],
            'interrupts' => $state['interrupts'],
            'transcriptPath' => null,
            'capabilities' => ['streaming' => true],
        ];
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
        $conversations = $this->conversations->agentConversations($bot->name(), $driver->thread($user, null, $bot->name()));

        [$type, $key] = $driver->participant($user);

        $latest = Conversation::query()
            ->whereIn('id', array_values($conversations))
            ->where('participant_type', $type)
            ->where('participant_id', $key)
            ->orderByDesc('updated_at')
            ->value('id');

        $conversation = array_search($latest, $conversations, true);

        return is_string($latest) && is_string($conversation) ? [$conversation, $latest] : [null, null];
    }

    /**
     * @return array<int, ConversationMessage>
     */
    protected function messages(?string $agentConversation): array
    {
        if ($agentConversation === null) {
            return [];
        }

        return ConversationMessage::query()
            ->where('conversation_id', $agentConversation)
            ->orderByDesc('id')
            ->limit(static::MAX_MESSAGES)
            ->get()
            ->reverse()
            ->values()
            ->all();
    }
}
