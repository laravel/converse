<?php

declare(strict_types=1);

use Laravel\Converse\Drivers\Terminal\Screen;
use Laravel\Converse\Enums\TerminalDisplay;

it('pretty prints a structured tool result', function (mixed $outcome, array $expected): void {
    expect(Screen::tool('lookup', [], $outcome, 12, false, TerminalDisplay::Full, 60))->toContain(...$expected);
})->with([
    'array' => [['status' => 'shipped'], ['{', '&quot;status&quot;: &quot;shipped&quot;']],
    'collection' => [collect(['sku' => 'A1']), ['&quot;sku&quot;: &quot;A1&quot;']],
    'boolean' => [false, ['false']],
    'null' => [null, ['null']],
]);
