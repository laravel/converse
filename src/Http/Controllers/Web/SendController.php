<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers\Web;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Laravel\Ai\AgentUserInteraction\AgentUserInteraction;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Converse\Bot;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Exceptions\AgentException;
use Symfony\Component\HttpFoundation\Response;

class SendController
{
    public function __construct(protected BotRegistrar $registrar, protected Container $container) {}

    public function __invoke(Request $request, string $bot, string $connection): Response
    {
        abort_unless($this->registrar->has($bot), 404);

        $registered = $this->registrar->registered($bot);

        abort_unless($registered->isAgentBot() && $registered->hasConnection($connection), 404);
        abort_if($request->user() === null, 401);

        $input = AgentUserInteraction::chat($request);

        abort_if(! $input->message() instanceof UserMessage && ! $input->decisions() instanceof Decisions, 422, 'The turn has no user message.');

        if ($request->hasSession()) {
            $request->session()->save();
        }

        return $this->agent($registered)
            ->stream($input)
            ->usingProtocol($input->protocol())
            ->toResponse($request);
    }

    protected function agent(Bot $bot): Agent
    {
        $resolver = $bot->agentResolver();

        $agent = $resolver instanceof Closure
            ? $this->container->call($resolver)
            : $this->container->make((string) $resolver);

        return $agent instanceof Agent
            ? $agent
            : throw new AgentException("Bot [{$bot->name()}] did not resolve a Laravel AI agent.");
    }
}
