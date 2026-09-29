<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\Slack\SendEphemeralMessage;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User;

it('sends an ephemeral message to the active thread user', function (): void {
    Converse::fake();
    $context = app(ThreadContext::class);
    $thread = new Thread('fake', 'channel-1', 'thread-1', new User('user-1', 'Taylor'));

    $context->for($thread, function (): void {
        expect(new SendEphemeralMessage()->handle(new Request(['text' => 'Only for you'])))
            ->toStartWith('Ephemeral message [');
    });
});

it('reports a thread with no recipient instead of throwing', function (): void {
    Converse::fake();
    $context = app(ThreadContext::class);

    $context->for(new Thread('fake', 'channel-1', 'thread-1'), function (): void {
        expect(new SendEphemeralMessage()->handle(new Request(['text' => 'Only for you'])))
            ->toBe('The active thread has no known sender to receive an ephemeral message.');
    });
});
