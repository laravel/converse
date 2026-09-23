<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers\Web;

use Illuminate\Http\JsonResponse;
use Laravel\Ai\Contracts\Agent;
use Laravel\Converse\Ai\AgentTurn;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Drivers\Web\WebDriver;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Http\Requests\Web\WebChatRequest;
use Laravel\Converse\Runs\TurnRunner;
use Laravel\Converse\RunState;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Throwable;

use function Illuminate\Support\defer;

class WebChatController
{
    public function __construct(
        protected RunStore $runs,
        protected TurnRunner $turns,
        protected ThreadContext $context,
    ) {}

    public function __invoke(WebChatRequest $request): JsonResponse
    {
        $thread = $request->thread();
        $runId = $request->runId();
        $leaseSeconds = $request->driver()->leaseSeconds();

        $turn = new AgentTurn($this->agent($request, $thread), $request->chat(), $thread, $runId, $request->participant());

        if (! $this->runs->claim($thread, $runId, WebDriver::STREAM_VERSION, $leaseSeconds, RunStatus::Queued)) {
            return $this->busy($thread);
        }

        $cursor = $this->begin($turn, $runId);

        defer(function () use ($turn, $request, $runId, $leaseSeconds): void {
            ignore_user_abort(true);
            set_time_limit(0);

            $this->turns->run($turn, $request->threadId(), $runId, $leaseSeconds);
        });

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

    protected function begin(AgentTurn $turn, string $runId): int
    {
        try {
            return $this->turns->begin($turn, $runId);
        } catch (Throwable $throwable) {
            $this->runs->finish($runId, RunStatus::Failed);

            throw $throwable;
        }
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
