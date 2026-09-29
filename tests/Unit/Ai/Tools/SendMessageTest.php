<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\SendMessage;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

it('posts an additional message to the active thread', function (): void {
    $fake = Converse::fake();
    $context = app(ThreadContext::class);
    $thread = new Thread('fake', 'channel-1', 'thread-1');

    $context->for($thread, function (): void {
        expect(new SendMessage()->handle(new Request(['text' => 'Still working on it'])))
            ->toBe('Message [fake-1] sent.');
    });

    expect((string) $fake->sent()[0]['content'])->toBe('Still working on it')
        ->and($fake->sent()[0]['thread'])->toEqual($thread);
});

it('rejects a missing text argument', function (): void {
    new SendMessage()->handle(new Request([]));
})->throws(ValidationException::class, 'The text field is required.');
