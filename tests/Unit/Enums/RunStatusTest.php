<?php

declare(strict_types=1);

use Laravel\Converse\Enums\RunStatus;

it('knows which statuses are settled', function (RunStatus $status, bool $settled): void {
    expect($status->settled())->toBe($settled);
})->with([
    [RunStatus::Queued, false],
    [RunStatus::Running, false],
    [RunStatus::Done, true],
    [RunStatus::Failed, true],
    [RunStatus::Cancelled, true],
]);
