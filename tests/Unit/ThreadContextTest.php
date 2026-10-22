<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Routing\CallbackRegistry;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User;

beforeEach(function (): void {
    config()->set('converse.callbacks.signing_secret', 'callback-secret');
});

function deployCard(): Card
{
    return Card::make('Deploy')->withChildren(Actions::make(
        Button::make('go')->withCallbackUrl('https://hooks.example.com/deploy'),
    ));
}

it('releases the thread once the scope returns', function (): void {
    $context = app(ThreadContext::class);

    $inside = $context->for(threadId(), fn (): ?Thread => $context->thread());

    expect($inside?->encode())->toBe(threadId()->encode())
        ->and($context->thread())->toBeNull();
});

it('releases the thread when the scope throws', function (): void {
    $context = app(ThreadContext::class);

    try {
        $context->for(threadId(), fn () => throw new RuntimeException('failed'));
    } catch (RuntimeException) {
    }

    expect($context->thread())->toBeNull();
});

it('restores the outer thread of a nested scope', function (): void {
    $context = app(ThreadContext::class);

    $outer = $context->for(threadId(), function () use ($context): ?Thread {
        $context->for(threadId(channel: 'C2'), fn (): null => null);

        return $context->thread();
    });

    expect($outer?->channel()->id())->toBe('C1')
        ->and($context->thread())->toBeNull();
});

it('exposes the thread id of a scoped thread', function (): void {
    Converse::fake();
    $context = app(ThreadContext::class);
    $thread = new Thread('fake', 'channel-1');

    $context->for($thread, function () use ($context, $thread): void {
        expect($context->thread())->toBe($thread);
    });

    expect($context->thread())->toBeNull();
});

it('restores the handled thread once a send scopes another thread', function (): void {
    Converse::fake();
    $context = app(ThreadContext::class);
    $thread = new Thread('fake', 'channel-1');

    $context->for($thread, function () use ($context, $thread): void {
        $context->for(threadId(channel: 'C2'), function () use ($context): void {
            expect($context->thread()?->channel()->id())->toBe('C2');
        });

        expect($context->thread())->toBe($thread);
    });
});

it('releases the thread after answering back to it', function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.1'])]);

    Converse::connection('slack')->sendMessage(threadId(), deployCard());

    expect(app(ThreadContext::class)->thread())->toBeNull();
});

it('binds a card callback to the bot that answered back', function (): void {
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');
    Http::fake(['slack.com/*' => Http::response(['ok' => true, 'ts' => '1700.1'])]);

    Converse::bot('support')->connection('slack');
    threadId()->withBot('support')->send(deployCard());

    $action = new Action(threadId(), 'go', new User('U1'), value: slackApprovalCardToken());
    $registry = app(CallbackRegistry::class);

    expect($registry->resolve($action->withThread(threadId()->withBot('sales'))))->toBeNull()
        ->and($registry->resolve($action->withThread(threadId()->withBot('support')))?->url())->toBe('https://hooks.example.com/deploy');
});

it('releases the thread when answering back fails', function (): void {
    config()->set('converse.connections.telegram.bot_token', 'test-token');
    config()->set('converse.connections.telegram.bot_username', 'converse_bot');
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'chat not found'], 400)]);

    expect(fn (): SentMessage => Converse::connection('telegram')->sendMessage(threadId('telegram'), deployCard()))
        ->toThrow(DriverRequestException::class)
        ->and(app(ThreadContext::class)->thread())->toBeNull();
});
