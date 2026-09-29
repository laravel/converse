<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Laravel\Converse\Contracts\Drivers\SupportsAddReactions;
use Laravel\Converse\Contracts\Drivers\SupportsRemoveReactions;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Thread;

class ReactingDriver extends BareReactingDriver implements SupportsAddReactions, SupportsRemoveReactions
{
    /** @var array<int, array{Thread, string, Emoji|string}> */
    public array $reactions = [];

    /** @var array<int, array{Thread, string, Emoji|string}> */
    public array $removedReactions = [];

    public function addReaction(Thread $thread, string $messageId, Emoji|string $emoji): void
    {
        $this->reactions[] = [$thread, $messageId, $emoji];
    }

    public function removeReaction(Thread $thread, string $messageId, Emoji|string $emoji): void
    {
        $this->removedReactions[] = [$thread, $messageId, $emoji];
    }
}
