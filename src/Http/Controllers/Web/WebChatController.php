<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers\Web;

use Illuminate\Contracts\Container\Container;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\ConversationStore as AiConversationStore;
use Laravel\Ai\Contracts\VerifiesConversationOwnership;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Converse\Ai\AgentRunner;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Http\Requests\Web\WebChatRequest;
use Laravel\Converse\ThreadContext;
use Symfony\Component\HttpFoundation\Response;

class WebChatController
{
    public function __construct(
        protected ConversationStore $conversations,
        protected ThreadContext $context,
        protected Container $container,
    ) {}

    public function __invoke(WebChatRequest $request): Response
    {
        $input = $request->chat();

        if ($request->hasSession()) {
            $request->session()->save();
        }

        return $this->stream($this->agent($request), $request)
            ->usingProtocol($input->protocol())
            ->toResponse($request);
    }

    protected function agent(WebChatRequest $request): Agent
    {
        $thread = $request->thread();

        return $this->context->for($thread, fn (): Agent => $request->bot()->resolveAgent(['thread' => $thread]));
    }

    protected function stream(Agent $agent, WebChatRequest $request): StreamableAgentResponse
    {
        if (! AgentRunner::remembersConversations($agent)) {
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
}
