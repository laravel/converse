<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Concerns;

use Closure;
use Illuminate\Container\Container;
use Laravel\Ai\Concerns\RemembersConversations as RemembersConversationsConcern;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\RemembersConversations;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\ToolNameResolver;
use Laravel\Converse\AgentBot;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Exceptions\AgentException;
use Laravel\Converse\Thread;

trait ResolvesAgents
{
    /**
     * @phpstan-assert-if-true RemembersConversations $agent
     */
    protected function remembersConversations(Agent $agent): bool
    {
        return $agent instanceof RemembersConversations
            || in_array(RemembersConversationsConcern::class, class_uses_recursive($agent), true);
    }

    protected function agentFor(AgentBot $bot, Message $message, Thread $thread): Agent
    {
        $resolver = $bot->agentResolver();

        $agent = $this->context->for($thread, fn (): mixed => $resolver instanceof Closure
            ? $this->container->call($resolver, ['message' => $message, 'thread' => $thread])
            : $this->container->make($resolver));

        if (! $agent instanceof Agent) {
            throw new AgentException("Bot [{$bot->name()}] did not resolve a Laravel AI agent.");
        }

        return $this->withConverseTools($agent, $bot);
    }

    protected function scheduledInstruction(): string
    {
        return implode("\n", [
            '<scheduled_turn>',
            'A schedule started this turn, so nobody is waiting on an answer.',
            'When the prompt makes delivery conditional and there is nothing to report, reply with exactly '.static::SILENT.' and nothing else. That reply is never delivered.',
            '</scheduled_turn>',
        ]);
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

            $toolset = $bot->tools();

            return [
                ...$declared,
                ...$toolset->reject(static fn (Tool $tool): bool => in_array(ToolNameResolver::resolve($tool), $names, true)),
            ];
        });

        return $agent;
    }
}
