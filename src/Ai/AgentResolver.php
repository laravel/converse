<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Illuminate\Container\Container;
use Laravel\Ai\Concerns\RemembersConversations as RemembersConversationsTrait;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\ConversationStore as AiConversationStore;
use Laravel\Ai\Contracts\PaginatesConversations;
use Laravel\Ai\Contracts\RemembersConversations;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Middleware\RememberConversation;
use Laravel\Ai\Storage\StoredMessage;
use Laravel\Ai\Tools\ToolNameResolver;
use Laravel\Converse\AgentBot;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

class AgentResolver
{
    public function __construct(protected ThreadContext $context) {}

    public function resolve(AgentBot $bot, Message|Command $event, Thread $thread): Agent
    {
        $agent = $this->context->for($thread, fn (): Agent => $bot->resolveAgent(['message' => $event, 'thread' => $thread]));

        return $this->withConverseTools($agent, $bot);
    }

    /**
     * @param  Agent|class-string<Agent>  $agent
     *
     * @phpstan-assert RemembersConversations|class-string<RemembersConversations> $agent
     */
    public static function assertRemembersOnWeb(string $bot, Agent|string $agent): void
    {
        if (static::remembers($agent)) {
            return;
        }

        $class = is_string($agent) ? $agent : $agent::class;

        throw new InvalidBotException(
            "Bot [{$bot}] cannot bind agent [{$class}] to a web connection. Web agents must remember their conversation, so implement ["
            .RemembersConversations::class.'] or use the ['.RemembersConversationsTrait::class.'] trait.',
        );
    }

    /**
     * @param  Agent|class-string<Agent>  $agent
     *
     * @phpstan-assert-if-true RemembersConversations|class-string<RemembersConversations> $agent
     */
    public static function remembers(Agent|string $agent): bool
    {
        if ($agent instanceof Agent) {
            return RememberConversation::appliesTo($agent);
        }

        return is_subclass_of($agent, RemembersConversations::class)
            || in_array(RemembersConversationsTrait::class, class_uses_recursive($agent));
    }

    public static function newestStoredMessage(AiConversationStore $store, string $conversationId): ?StoredMessage
    {
        if (! $store instanceof PaginatesConversations) {
            return null;
        }

        return collect($store->paginateConversationMessages($conversationId, 1)->items())->first();
    }

    protected function withConverseTools(Agent $agent, AgentBot $bot): Agent
    {
        if (! method_exists($agent, 'withTools')) {
            return $agent;
        }

        $name = $bot->name();

        $agent->withTools(static function (array $declared) use ($name): array {
            $names = array_map(
                ToolNameResolver::resolve(...),
                array_filter($declared, static fn (object $tool): bool => $tool instanceof Tool),
            );

            /** @var AgentBot $bot */
            $bot = Container::getInstance()->make(BotRegistrar::class)->get($name);

            $toolset = $bot->toolset();

            return [
                ...$declared,
                ...$toolset->reject(static fn (Tool $tool): bool => in_array(ToolNameResolver::resolve($tool), $names)),
            ];
        });

        return $agent;
    }
}
