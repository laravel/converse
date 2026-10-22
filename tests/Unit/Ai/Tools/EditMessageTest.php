<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\EditMessage;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

it('edits a message in the active thread', function (): void {
    $fake = Converse::fake();
    $context = app(ThreadContext::class);
    $thread = new Thread('fake', 'channel-1', 'thread-1');
    $sent = $thread->send('Hello');

    $context->for($thread, function () use ($sent): void {
        expect(new EditMessage()->handle(new Request(['message_id' => $sent->id(), 'text' => 'Updated'])))
            ->toBe("Message [{$sent->id()}] edited.");
    });

    expect($fake->edited()[0]['thread'])->toEqual($thread);
});

it('refuses to edit a message this bot did not post', function (): void {
    $fake = Converse::fake();
    $context = app(ThreadContext::class);
    $thread = new Thread('fake', 'channel-1', 'thread-1');

    $context->for($thread, function (): void {
        expect(new EditMessage()->handle(new Request(['message_id' => 'message-1', 'text' => 'Updated'])))
            ->toBe('That message was not posted by this bot, so it cannot be edited.');
    });

    expect($fake->edited())->toBeEmpty();
});

it('refuses to edit a message this bot posted in a sibling thread', function (): void {
    $fake = Converse::fake();
    $sibling = new Thread('fake', 'channel-1', 'thread-2')->send('Hello');
    $thread = new Thread('fake', 'channel-1', 'thread-1');

    app(ThreadContext::class)->for($thread, function () use ($sibling): void {
        expect(new EditMessage()->handle(new Request(['message_id' => $sibling->id(), 'text' => 'Hijacked'])))
            ->toBe('That message was not posted by this bot, so it cannot be edited.');
    });

    expect($fake->edited())->toBeEmpty();
});
