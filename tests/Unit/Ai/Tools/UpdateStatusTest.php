<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\UpdateStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

it('updates the typing status of the active thread', function (): void {
    $fake = Converse::fake();
    $context = app(ThreadContext::class);
    $thread = new Thread('fake', 'channel-1', 'thread-1');

    $context->for($thread, function (): void {
        expect(new UpdateStatus()->handle(new Request(['status' => 'Searching documentation'])))
            ->toBe('Typing indicator updated.');
    });

    expect($fake->statuses()[0]['thread'])->toEqual($thread)
        ->and($fake->statuses()[0]['status'])->toBe('Searching documentation');
});
