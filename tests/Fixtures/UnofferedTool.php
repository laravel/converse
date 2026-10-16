<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Contracts\Offerable;
use Laravel\Converse\Thread;

class UnofferedTool implements Offerable, Tool
{
    public function description(): string
    {
        return 'Never offered.';
    }

    public function isOfferedTo(Thread $thread): bool
    {
        return false;
    }

    public function handle(Request $request): string
    {
        return '';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
