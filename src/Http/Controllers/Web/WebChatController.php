<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers\Web;

use Closure;
use Illuminate\Http\JsonResponse;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Converse\Ai\AgentTurn;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Drivers\Web\WebChatOptions;
use Laravel\Converse\Drivers\Web\WebDriver;
use Laravel\Converse\Drivers\Web\WebTranscript;
use Laravel\Converse\Drivers\Web\WebTurnFactory;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Exceptions\ConverseException;
use Laravel\Converse\Http\Requests\Web\WebChatRequest;
use Laravel\Converse\Jobs\RunWebTurn;
use Laravel\Converse\Routing\EventRouter;
use Laravel\Converse\Runs\TurnRunner;
use Laravel\Converse\Thread;
use Throwable;

class WebChatController
{
    public function __construct(
        protected RunStore $runs,
        protected TurnRunner $turns,
        protected WebTurnFactory $factory,
        protected EventRouter $router,
        protected WebTranscript $transcript,
    ) {}

    public function __invoke(WebChatRequest $request): JsonResponse
    {
        $bot = $request->bot();
        $thread = $request->thread();
        $options = $request->driver()->options();
        $event = $request->driver()->event($bot, $thread, $request->chat(), $request->participant(), $request->messageId());

        if (! $this->answers($request, $event)) {
            return new JsonResponse(['message' => 'Nothing on this bot answers that message.'], 422, ['Cache-Control' => 'no-store']);
        }

        if (! $this->decidesPendingApprovals($request)) {
            return new JsonResponse(['message' => 'Approval decisions do not match the pending tool calls.', 'code' => 'approval_mismatch'], 409, ['Cache-Control' => 'no-store']);
        }

        if (! $this->runs->claim($thread, $request->runId(), WebDriver::STREAM_VERSION, $options->expirySeconds(), RunStatus::Queued)) {
            return $this->busy($thread);
        }

        $cursor = $this->finishingRunOnFailure($request->runId(), fn (): int => $this->start($request, $event, $options));

        return new JsonResponse([
            'threadId' => $request->threadId(),
            'runId' => $request->runId(),
            'cursor' => $cursor,
        ], 202, ['Cache-Control' => 'no-store']);
    }

    protected function answers(WebChatRequest $request, Message|Command $event): bool
    {
        $bot = $request->bot();

        if ($request->chat()->decisions() instanceof Decisions) {
            return $bot->isAgentBot();
        }

        if ($event instanceof Command || $bot->isAgentBot()) {
            return true;
        }

        return $this->router->answers($bot, $event, $request->thread());
    }

    protected function decidesPendingApprovals(WebChatRequest $request): bool
    {
        $decisions = $request->chat()->decisions();

        if (! $decisions instanceof Decisions) {
            return true;
        }

        $pending = $this->transcript->pendingApprovalIds($request->thread());

        if ($pending === null) {
            return true;
        }

        $decided = collect(array_keys($decisions->all()))->reject(fn (string $id): bool => $id === '*');

        return $pending !== [] && $decided->diff($pending)->isEmpty();
    }

    protected function start(WebChatRequest $request, Message|Command $event, WebChatOptions $options): int
    {
        $turn = $this->factory->make($request->bot(), $event, $request->thread(), $request->chat(), $request->participant(), $request->runId());

        $cursor = $this->turns->recordPrompt($turn, $request->runId());

        $this->dispatch(new RunWebTurn(
            bot: $request->bot()->name(),
            thread: $request->thread(),
            runId: $request->runId(),
            input: $request->chatInput(),
            participant: $request->participant(),
            timeout: $options->runTimeoutSeconds,
            messageId: $request->messageId(),
            conversationId: $turn instanceof AgentTurn ? $turn->conversationId() : null,
            userMessageId: $turn instanceof AgentTurn ? $turn->userMessageId() : null,
        ), $options);

        return $cursor;
    }

    protected function dispatch(RunWebTurn $job, WebChatOptions $options): void
    {
        if (! $options->runsTurnsAfterResponse()) {
            $this->assertQueueOutlastsTurn($options);
        }

        dispatch($job)->afterResponse($options->runsTurnsAfterResponse());
    }

    protected function assertQueueOutlastsTurn(WebChatOptions $options): void
    {
        $connection = config('converse.queue.connection') ?? config('queue.default');
        $retryAfter = config("queue.connections.{$connection}.retry_after");

        if (! is_numeric($retryAfter) || (int) $retryAfter > $options->runTimeoutSeconds) {
            return;
        }

        throw new ConverseException("Queue connection [{$connection}] retries jobs after [{$retryAfter}] seconds, within a web turn's [{$options->runTimeoutSeconds}] second run timeout. Raise its [retry_after] above the run timeout.");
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

    protected function busy(Thread $thread): JsonResponse
    {
        $live = $this->runs->liveRun($thread);

        return new JsonResponse([
            'message' => 'This chat thread is already answering.',
            'runId' => $live?->id,
            'tail' => $live->lastSequence ?? -1,
        ], 409, ['Cache-Control' => 'no-store']);
    }
}
