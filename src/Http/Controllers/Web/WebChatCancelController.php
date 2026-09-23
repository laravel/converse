<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers\Web;

use Illuminate\Http\JsonResponse;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Http\Requests\Web\WebChatCancelRequest;
use Laravel\Converse\Runs\TurnEvents;
use Laravel\Converse\RunState;

class WebChatCancelController
{
    public function __construct(protected RunStore $runs) {}

    public function __invoke(WebChatCancelRequest $request): JsonResponse
    {
        $run = $this->runs->findRun($request->thread(), $request->runId());

        if (! $run instanceof RunState) {
            return $this->noActiveRun();
        }

        if (! $this->runs->cancel($run->id(), TurnEvents::cancelled($request->threadId(), $run->id()))) {
            return $this->noActiveRun();
        }

        return new JsonResponse(['status' => 'accepted', 'threadId' => $request->threadId(), 'runId' => $run->id()], 202, ['Cache-Control' => 'no-store']);
    }

    protected function noActiveRun(): JsonResponse
    {
        return new JsonResponse(['status' => 'no_active_run'], 200, ['Cache-Control' => 'no-store']);
    }
}
