<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers\Web;

use Closure;
use Illuminate\Http\JsonResponse;
use Laravel\Ai\Contracts\Agent;
use Laravel\Converse\Ai\AgentTurn;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Contracts\Turn;
use Laravel\Converse\Drivers\Web\HandlerTurn;
use Laravel\Converse\Drivers\Web\WebDriver;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Exceptions\DuplicateMessageException;
use Laravel\Converse\Http\Requests\Web\WebChatRequest;
use Laravel\Converse\Jobs\RunWebTurn;
use Laravel\Converse\Routing\EventRouter;
use Laravel\Converse\Runs\TurnRunner;
use Laravel\Converse\RunState;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Throwable;

class WebChatController
{
    public function __construct(
        protected RunStore $runs,
        protected TurnRunner $turns,
        protected ThreadContext $context,
        protected EventRouter $router,
    ) {}

    public function __invoke(WebChatRequest $request): JsonResponse
    {
        if (! $this->answers($request)) {
            return new JsonResponse(['message' => 'Nothing on this bot answers that message.'], 422, ['Cache-Control' => 'no-store']);
        }

        $thread = $request->thread();
        $runId = $request->runId();
        $driver = $request->driver();

        if (! $this->runs->claim($thread, $runId, WebDriver::STREAM_VERSION, $driver->timeoutSeconds(), RunStatus::Queued)) {
            return $this->busy($thread);
        }

        try {
            [$turn, $cursor] = $this->finishingRunOnFailure($runId, function () use ($request, $thread, $runId): array {
                $turn = $this->turn($request, $thread, $runId);

                return [$turn, $this->turns->recordPrompt($turn, $runId)];
            });
        } catch (DuplicateMessageException) {
            return new JsonResponse(['message' => 'This message was already sent.', 'runId' => null, 'tail' => -1], 409, ['Cache-Control' => 'no-store']);
        }

        $job = new RunWebTurn(
            bot: $request->bot()->name(),
            thread: $thread,
            runId: $runId,
            input: $request->chatInput(),
            participant: $request->participant(),
            messageId: $request->message()->id(),
            conversationId: $turn instanceof AgentTurn ? $turn->conversationId() : null,
            userMessageId: $turn instanceof AgentTurn ? $turn->userMessageId() : null,
        );

        dispatch($job)->afterResponse($driver->runsTurnsAfterResponse());

        return new JsonResponse([
            'threadId' => $request->threadId(),
            'runId' => $runId,
            'cursor' => $cursor,
        ], 202, ['Cache-Control' => 'no-store']);
    }

    protected function agent(WebChatRequest $request, Thread $thread): Agent
    {
        return $this->context->for($thread, fn (): Agent => $request->bot()->resolveAgent(['thread' => $thread]));
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    protected function finishingRunOnFailure(string $runId, Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (Throwable $throwable) {
            $this->runs->finish($runId, RunStatus::Failed);

            throw $throwable;
        }
    }

    protected function answers(WebChatRequest $request): bool
    {
        $event = $request->event();

        return $event instanceof Command
            || $request->bot()->isAgentBot()
            || $this->router->answers($request->bot(), $event, $request->thread());
    }

    protected function turn(WebChatRequest $request, Thread $thread, string $runId): Turn
    {
        $event = $request->event();

        if ($event instanceof Command || ! $request->bot()->isAgentBot()) {
            return new HandlerTurn($request->bot(), $event, $request->driver(), $runId);
        }

        return new AgentTurn($this->agent($request, $thread), $request->chat(), $thread, $runId, $request->participant());
    }

    protected function busy(Thread $thread): JsonResponse
    {
        $live = $this->runs->liveRun($thread);

        return new JsonResponse([
            'message' => 'This chat thread is already answering.',
            'runId' => $live?->id,
            'tail' => $live instanceof RunState ? $live->lastSequence : -1,
        ], 409, ['Cache-Control' => 'no-store']);
    }
}
