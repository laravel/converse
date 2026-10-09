<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers\Web;

use Closure;
use Illuminate\Http\JsonResponse;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Converse\AgentBot;
use Laravel\Converse\Ai\AgentTurn;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Contracts\Turn;
use Laravel\Converse\Drivers\Web\WebChatOptions;
use Laravel\Converse\Drivers\Web\WebTranscript;
use Laravel\Converse\Drivers\Web\WebTurnFactory;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Exceptions\DuplicateMessageException;
use Laravel\Converse\Http\Requests\Web\WebChatRequest;
use Laravel\Converse\Jobs\RunWebTurn;
use Laravel\Converse\Routing\EventRouter;
use Laravel\Converse\Runs\TurnRunner;
use Laravel\Converse\RunState;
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
            return $this->noStore(['message' => 'Nothing on this bot answers that message.'], 422);
        }

        $options->assertQueueOutlastsTurn();

        $live = $this->runs->liveRun($thread);

        if ($live instanceof RunState) {
            return $this->busy($request, $live);
        }

        if ($this->alreadyAnswered($request)) {
            return $this->duplicate($request);
        }

        if (! $this->decisionsMatchPendingApprovals($request)) {
            return $this->approvalMismatch($thread);
        }

        if (! $this->runs->claim($thread, $request->runId(), $options->expirySeconds(), $request->messageId())) {
            return $this->busy($request, $this->runs->liveRun($thread));
        }

        return $this->accept($request, $event, $options);
    }

    protected function answers(WebChatRequest $request, Message|Command $event): bool
    {
        if ($request->chat()->decisions() instanceof Decisions) {
            return $request->bot() instanceof AgentBot;
        }

        if ($event instanceof Command) {
            return true;
        }

        return $this->router->answers($request->bot(), $event, $request->thread());
    }

    protected function alreadyAnswered(WebChatRequest $request): bool
    {
        $messageId = $request->messageId();

        if ($messageId === null) {
            return false;
        }

        return $this->runs->answered($request->thread(), $messageId);
    }

    protected function decisionsMatchPendingApprovals(WebChatRequest $request): bool
    {
        $decisions = $request->chat()->decisions();

        if (! $decisions instanceof Decisions) {
            return true;
        }

        $pending = $this->transcript->pendingApprovals($request->thread());

        if ($pending === null) {
            return true;
        }

        $ids = collect(array_keys($decisions->all()));
        $decided = $ids->reject(fn (string $id): bool => $id === '*');
        $pendingIds = collect($pending)->pluck('id');

        if ($decided->isEmpty() || $decided->diff($pendingIds)->isNotEmpty()) {
            return false;
        }

        return $ids->contains('*') || $pendingIds->diff($decided)->isEmpty();
    }

    protected function accept(WebChatRequest $request, Message|Command $event, WebChatOptions $options): JsonResponse
    {
        try {
            $offset = $this->finishingRunOnFailure($request, fn (): int => $this->start($request, $event, $options));
        } catch (DuplicateMessageException) {
            return $this->duplicate($request);
        }

        return $this->noStore([
            'threadId' => $request->threadId(),
            'runId' => $request->runId(),
            'offset' => $offset,
        ], 202);
    }

    protected function start(WebChatRequest $request, Message|Command $event, WebChatOptions $options): int
    {
        $turn = $this->factory->make($request->bot(), $event, $request->thread(), $request->chat(), $request->participant(), $request->runId());

        $prompt = $this->turns->recordPrompt($turn, $request->runId());

        $this->dispatchTurn($request, $event, $options, $turn);

        return $prompt->previousSequence();
    }

    protected function dispatchTurn(WebChatRequest $request, Message|Command $event, WebChatOptions $options, Turn $turn): void
    {
        try {
            dispatch(new RunWebTurn(
                thread: $request->thread(),
                event: $event,
                runId: $request->runId(),
                input: $request->chatInput(),
                participant: $request->participant(),
                timeout: $options->runTimeoutSeconds(),
                conversationId: $turn instanceof AgentTurn ? $turn->conversationId() : null,
                userMessageId: $turn instanceof AgentTurn ? $turn->userMessageId() : null,
            ))->afterResponse($options->runsTurnsAfterResponse());
        } catch (Throwable $throwable) {
            $this->turns->abandon($request->runId());

            throw $throwable;
        }
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    protected function finishingRunOnFailure(WebChatRequest $request, Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (Throwable $throwable) {
            $this->runs->finish($request->runId(), RunStatus::Failed);

            throw $throwable;
        }
    }

    protected function approvalMismatch(Thread $thread): JsonResponse
    {
        return $this->noStore([
            'message' => 'Approval decisions do not match the pending tool calls.',
            'code' => 'approval_mismatch',
            'approvals' => collect($this->transcript->pendingApprovals($thread) ?? [])->toArray(),
        ], 409);
    }

    protected function duplicate(WebChatRequest $request): JsonResponse
    {
        return $this->noStore([
            'message' => 'This message was already sent.',
            'threadId' => $request->threadId(),
            'runId' => null,
            'offset' => $this->runs->lastEventSequence($request->thread()),
        ], 409);
    }

    protected function busy(WebChatRequest $request, ?RunState $live): JsonResponse
    {
        return $this->noStore([
            'message' => 'This chat thread is already answering.',
            'threadId' => $request->threadId(),
            'runId' => $live?->id(),
            'offset' => $live?->offset() ?? $this->runs->lastEventSequence($request->thread()),
        ], 409);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function noStore(array $payload, int $status): JsonResponse
    {
        return new JsonResponse($payload, $status, ['Cache-Control' => 'no-store']);
    }
}
