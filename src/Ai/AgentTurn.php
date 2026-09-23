<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Laravel\Ai\AgentUserInteraction\Chat;
use Laravel\Ai\Contracts\Agent;
use Laravel\Converse\Contracts\Turn;
use Laravel\Converse\Runs\RunEventWriter;

class AgentTurn implements Turn
{
    public function __construct(
        protected Agent $agent,
        protected Chat $input,
        protected string $threadId,
        protected string $runId,
    ) {}

    public function name(): string
    {
        return $this->agent::class;
    }

    public function run(RunEventWriter $events): void
    {
        $stream = new AgentEventStream($this->threadId, $this->runId);

        foreach ($stream->events($this->agent->stream($this->input)) as $event) {
            $events->write($event);
        }
    }
}
