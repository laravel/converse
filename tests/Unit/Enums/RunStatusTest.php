<?php

declare(strict_types=1);

use Laravel\Converse\Enums\RunStatus;

it('knows which statuses are finished', function (RunStatus $status, bool $finished): void {
    expect($status->isFinished())->toBe($finished);
})->with([
    [RunStatus::Queued, false],
    [RunStatus::Running, false],
    [RunStatus::Completed, true],
    [RunStatus::Failed, true],
    [RunStatus::Cancelled, true],
]);
