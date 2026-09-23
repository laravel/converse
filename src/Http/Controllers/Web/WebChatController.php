<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers\Web;

use Closure;
use Illuminate\Http\JsonResponse;
use Laravel\Ai\Contracts\Agent;
use Laravel\Converse\Ai\AgentTurn;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Drivers\Web\WebDriver;
use Laravel\Converse\Enums\RunStatus;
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
        if (! $request->bot()->isAgentBot()) {
            return $this->handlerBot($request);
        }

        $thread = $request->thread();
        $runId = $request->runId();
        $driver = $request->driver();

        if (! $this->runs->claim($thread, $runId, WebDriver::STREAM_VERSION, $driver->timeoutSeconds(), RunStatus::Queued)) {
            return $this->busy($thread);
        }

        [$turn, $cursor] = $this->finishingRunOnFailure($runId, function () use ($request, $thread, $runId): array {
            $turn = new AgentTurn($this->agent($request, $thread), $request->chat(), $thread, $runId, $request->participant());

            return [$turn, $this->turns->recordPrompt($turn, $runId)];
        });

        $job = new RunWebTurn(
            bot: $request->bot()->name(),
            thread: $thread,
            runId: $runId,
            input: $request->chatInput(),
            participant: $request->participant(),
            conversationId: $turn->conversationId(),
            userMessageId: $turn->userMessageId(),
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

    protected function handlerBot(WebChatRequest $request): JsonResponse
    {
        abort_if($this->router->answers($request->bot(), $request->message(), $request->thread()), 404, 'Handler bots do not answer on the web yet.');

        return new JsonResponse(['message' => 'Nothing on this bot answers that message.'], 422, ['Cache-Control' => 'no-store']);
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
