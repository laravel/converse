<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\GetUser;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Tests\Fixtures\BareReactingDriver;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User;

it('describes the sender driving the current turn by default', function (): void {
    Converse::fake();

    $context = app(ThreadContext::class);
    $thread = new Thread('fake', 'C1', 'T1', new User('U1', 'Jane', 'janedoe'));

    $context->for($thread, function (): void {
        expect(json_decode(new GetUser()->handle(new Request), true))->toBe([
            'id' => 'U1',
            'name' => 'Jane',
            'username' => 'janedoe',
            'is_bot' => false,
        ]);
    });
});

it('completes the sender from the platform profile', function (): void {
    Converse::fake()->withUsers(new User('U9', 'Sam Smith', 'samsmith'));

    $context = app(ThreadContext::class);
    $thread = new Thread('fake', 'C1', 'T1', new User('U9'));

    $context->for($thread, function (): void {
        expect(json_decode(new GetUser()->handle(new Request), true))->toBe([
            'id' => 'U9',
            'name' => 'Sam Smith',
            'username' => 'samsmith',
            'is_bot' => false,
        ]);
    });
});

it('reports when the active thread has no known sender', function (): void {
    Converse::fake();

    $context = app(ThreadContext::class);
    $thread = new Thread('fake', 'C1', 'T1');

    $context->for($thread, function (): void {
        expect(new GetUser()->handle(new Request))
            ->toBe('The active thread has no known sender.');
    });
});

it('describes another user seen in the active thread by id', function (): void {
    Converse::fake()->withUsers(new User('U7', 'Ada Lovelace', 'ada'));
    Converse::bot('demo')->connection('fake');
    $thread = new Thread('fake', 'C1', 'T1');
    $thread = Converse::bot('demo')->thread('fake', 'C1', 'T1');

    Converse::incoming('demo', Message::make($thread, 'Hi', new User('U7'), new DateTimeImmutable)->withDirectMessage()->withId('1'));

    app(ThreadContext::class)->for($thread, function (): void {
        expect(json_decode(new GetUser()->handle(new Request(['user_id' => 'U7'])), true))->toBe([
            'id' => 'U7',
            'name' => 'Ada Lovelace',
            'username' => 'ada',
            'is_bot' => false,
        ]);
    });
});

it('describes the sender by id even before they have spoken in the thread', function (): void {
    Converse::fake();

    $context = app(ThreadContext::class);
    $thread = new Thread('fake', 'C1', 'T1', new User('U1', 'Jane', 'janedoe'));

    $context->for($thread, function (): void {
        expect(json_decode(new GetUser()->handle(new Request(['user_id' => 'U1'])), true))->toBe([
            'id' => 'U1',
            'name' => 'Jane',
            'username' => 'janedoe',
            'is_bot' => false,
        ]);
    });
});

it('reports an anonymous sender as no known sender', function (): void {
    Converse::fake();

    app(ThreadContext::class)->for(new Thread('fake', 'C1', 'T1', User::anonymous()), function (): void {
        expect(new GetUser()->handle(new Request))->toBe('The active thread has no known sender.');
    });
});

it('describes the known sender by id on a platform without user lookups', function (): void {
    bindConnection(new BareReactingDriver(['name' => 'bare']), 'bare');

    $thread = new Thread('bare', 'C1', 'T1', new User('U1', 'Jane'));

    app(ThreadContext::class)->for($thread, function (): void {
        expect(json_decode(new GetUser()->handle(new Request(['user_id' => 'U1'])), true))->toMatchArray(['id' => 'U1', 'name' => 'Jane'])
            ->and(new GetUser()->handle(new Request(['user_id' => 'U2'])))->toBe('User [U2] has not been seen in the active thread.');
    });
});

it('refuses to look up a user that has not been seen in the active thread', function (): void {
    Converse::fake()->withUsers(new User('U7', 'Ada Lovelace', 'ada'));

    $context = app(ThreadContext::class);
    $thread = new Thread('fake', 'C1', 'T1', new User('U1', 'Jane'));

    $context->for($thread, function (): void {
        expect(new GetUser()->handle(new Request(['user_id' => 'U7'])))
            ->toBe('User [U7] has not been seen in the active thread.');
    });
});
