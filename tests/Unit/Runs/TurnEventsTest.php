<?php

declare(strict_types=1);

use Laravel\Converse\Runs\TurnEvents;

it('finishes a run paused on interrupts with an interrupt outcome', function (): void {
    $interrupts = [['id' => 'tool-1', 'reason' => 'tool_approval']];

    expect(TurnEvents::runFinished('thread-1', 'run-1'))->toBe(['type' => 'RUN_FINISHED', 'threadId' => 'thread-1', 'runId' => 'run-1'])
        ->and(TurnEvents::runFinished('thread-1', 'run-1', $interrupts))->toBe([
            'type' => 'RUN_FINISHED',
            'threadId' => 'thread-1',
            'runId' => 'run-1',
            'outcome' => ['type' => 'interrupt', 'interrupts' => $interrupts],
        ]);
});
