<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Ai\AgentUserInteraction\Chat;
use Laravel\Ai\Contracts\Agent;
use Laravel\Converse\Ai\AgentTurn;
use Laravel\Converse\Bot;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\Turn;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

class WebTurnFactory
{
    public function __construct(protected ThreadContext $context) {}

    public function runsOnHandler(Bot $bot, Message|Command $event): bool
    {
        return $event instanceof Command || ! $bot->isAgentBot();
    }

    public function make(
        Bot $bot,
        Message|Command $event,
        Thread $thread,
        Chat $input,
        Authenticatable $participant,
        string $runId,
        ?string $conversationId = null,
        ?string $userMessageId = null,
    ): Turn {
        if ($this->runsOnHandler($bot, $event)) {
            return new HandlerTurn($bot, $event, $runId);
        }

        return new AgentTurn(
            agent: $this->agent($bot, $event, $thread),
            input: $input,
            thread: $thread,
            runId: $runId,
            participant: $participant,
            conversationId: $conversationId,
            userMessageId: $userMessageId,
        );
    }

    protected function agent(Bot $bot, Message|Command $event, Thread $thread): Agent
    {
        return $this->context->for($thread, fn (): Agent => $bot->resolveAgent(['message' => $event, 'thread' => $thread]));
    }
}
