<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\RemoveReaction;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

it('removes a reaction from the active thread', function (): void {
    $fake = Converse::fake();
    $context = app(ThreadContext::class);
    $thread = new Thread('fake', 'channel-1', 'thread-1');

    $context->for($thread, function (): void {
        expect(new RemoveReaction()->handle(new Request(['message_id' => 'message-1', 'emoji' => 'white_check_mark'])))
            ->toBe('Reaction removed.');
    });

    expect($fake->removedReactions()[0]['thread'])->toEqual($thread);
});
