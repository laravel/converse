<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers\Web;

use Closure;
use Illuminate\Contracts\Container\Container;
use Laravel\Ai\Concerns\RemembersConversations as RemembersConversationsConcern;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\ConversationStore as AiConversationStore;
use Laravel\Ai\Contracts\RemembersConversations;
use Laravel\Ai\Contracts\VerifiesConversationOwnership;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Converse\Bot;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Exceptions\AgentException;
use Laravel\Converse\Http\Requests\Web\SendRequest;
use Symfony\Component\HttpFoundation\Response;

class SendController
{
    public function __construct(
        protected ConversationStore $conversations,
        protected Container $container,
    ) {}

    public function __invoke(SendRequest $request): Response
    {
        $input = $request->chat();

        if ($request->hasSession()) {
            $request->session()->save();
        }

        return $this->stream($this->agent($request->bot()), $request)
            ->usingProtocol($input->protocol())
            ->toResponse($request);
    }

    protected function stream(Agent $agent, SendRequest $request): StreamableAgentResponse
    {
        if (! $this->remembersConversations($agent)) {
            return $agent->stream($request->chat());
        }

        $bot = $request->bot()->name();
        $thread = $request->thread();
        $conversationId = $this->conversations->agentConversation($bot, $thread);

        if ($conversationId === null) {
            $agent->forParticipant($request->participant());
        } else {
            abort_unless($this->belongsTo($conversationId, $request->driver()->participant($request->participant())), 403);

            $agent->continue($conversationId, as: $request->participant());
        }

        return $agent->stream($request->chat())->then(function (StreamedAgentResponse $response) use ($bot, $thread): void {
            if ($response->conversationId !== null) {
                $this->conversations->putAgentConversation($bot, $thread, $response->conversationId);
            }
        });
    }

    /**
     * @param  array{string, string|int}  $participant
     */
    protected function belongsTo(string $conversationId, array $participant): bool
    {
        /** @var AiConversationStore $store */
        $store = $this->container->make(AiConversationStore::class);

        return ! $store instanceof VerifiesConversationOwnership
            || $store->conversationBelongsTo($conversationId, ...$participant);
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

    /**
     * @phpstan-assert-if-true RemembersConversations $agent
     */
    protected function remembersConversations(Agent $agent): bool
    {
        return $agent instanceof RemembersConversations
            || in_array(RemembersConversationsConcern::class, class_uses_recursive($agent), true);
    }
}
