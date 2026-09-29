<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Factory;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Drivers\Slack\BlockKitRenderer;
use Laravel\Converse\Exceptions\InvalidActionCallbackException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Routing\CallbackRegistry;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User;

function approvalCard(): Card
{
    return Card::make('Approval')->withChildren(Actions::make(
        Button::make('approve')->withValue('order-123')->withCallbackUrl('https://hooks.example.com/approval'),
    ));
}

function renderApproval(?Card $card = null, ?Thread $thread = null): string
{
    $payload = app(ThreadContext::class)->for(
        $thread ?? threadId(),
        fn (): array => BlockKitRenderer::render($card ?? approvalCard()),
    );

    return (string) $payload['blocks'][1]['elements'][0]['value'];
}

function click(string $token, string $actionId = 'approve', ?Thread $thread = null): Action
{
    return new Action($thread ?? threadId(), $actionId, new User('U1'), value: $token);
}

function renderApprovalForBot(string $bot, ?Card $card = null): string
{
    config()->set('converse.connections.slack.bot_token', 'xoxb-test');

    Converse::bot($bot)->connection('slack');

    $payload = app(ThreadContext::class)->for(
        threadId()->withBot($bot),
        fn (): array => BlockKitRenderer::render($card ?? approvalCard()),
    );

    return (string) $payload['blocks'][1]['elements'][0]['value'];
}

it('stores callback destinations outside platform action payloads', function (): void {
    $token = renderApproval();

    expect($token)->toStartWith(CallbackRegistry::PREFIX)
        ->and($token)->not->toContain('hooks.example.com', 'order-123');

    $callback = app(CallbackRegistry::class)->resolve(click($token));

    expect($callback?->url())->toBe('https://hooks.example.com/approval')
        ->and($callback?->value())->toBe('order-123')
        ->and($callback?->actionId())->toBe('approve')
        ->and($callback?->bot())->toBeNull()
        ->and($callback?->isOnce())->toBeFalse()
        ->and($callback?->channel()->encode())->toBe(threadId()->forChannel()->encode());
});

it('keeps the original value when the same card is rendered twice', function (): void {
    $card = approvalCard();

    $first = renderApproval($card);
    $second = renderApproval($card);

    expect($second)->not->toBe($first)
        ->and($card->children()[0]->children()[0]->value())->toBe('order-123');

    $registry = app(CallbackRegistry::class);

    expect($registry->resolve(click($first))?->value())->toBe('order-123')
        ->and($registry->resolve(click($second))?->url())->toBe('https://hooks.example.com/approval');
});

it('does not resolve a token replayed from another channel', function (): void {
    $token = renderApproval();

    expect(app(CallbackRegistry::class)->resolve(click($token, thread: threadId(channel: 'C2'))))->toBeNull();
});

it('does not resolve a token replayed from another connection', function (): void {
    $token = renderApproval();

    expect(app(CallbackRegistry::class)->resolve(click($token, thread: threadId('telegram'))))->toBeNull();
});

it('does not resolve a token replayed under another action', function (): void {
    $token = renderApproval();

    expect(app(CallbackRegistry::class)->resolve(click($token, 'deny')))->toBeNull();
});

it('resolves a token from any thread within the bound channel', function (): void {
    $token = renderApproval();

    $callback = app(CallbackRegistry::class)->resolve(click($token, thread: threadId(thread: '1700000000.000100')));

    expect($callback?->value())->toBe('order-123');
});

it('issues a fresh token when the same card is rendered into another channel', function (): void {
    $card = approvalCard();

    $first = renderApproval($card);
    $second = renderApproval($card, threadId(channel: 'C2'));

    expect($second)->not->toBe($first);

    $registry = app(CallbackRegistry::class);

    expect($registry->resolve(click($second, thread: threadId(channel: 'C2')))?->value())->toBe('order-123')
        ->and($registry->resolve(click($first))?->value())->toBe('order-123');
});

it('does not resolve a token registered by another bot', function (): void {
    $token = renderApprovalForBot('support');

    $registry = app(CallbackRegistry::class);

    expect($registry->resolve(click($token, thread: threadId()->withBot('sales'))))->toBeNull()
        ->and($registry->resolve(click($token, thread: threadId()->withBot('support')))?->value())->toBe('order-123');
});

it('issues a fresh token when another bot renders the same card', function (): void {
    $card = approvalCard();

    $first = renderApprovalForBot('support', $card);
    $second = renderApprovalForBot('sales', $card);

    expect($second)->not->toBe($first);
});

it('resolves a token registered outside of a bot for any bot', function (): void {
    $token = renderApproval();

    expect(app(CallbackRegistry::class)->resolve(click($token, thread: threadId()->withBot('support')))?->value())->toBe('order-123');
});

it('consumes a single use token once it has been resolved', function (): void {
    $card = Card::make('Approval')->withChildren(Actions::make(
        Button::make('approve')->withValue('order-123')->withCallbackUrl('https://hooks.example.com/approval')->once(),
    ));

    $token = renderApproval($card);
    $registry = app(CallbackRegistry::class);

    expect($registry->resolve(click($token))?->value())->toBe('order-123')
        ->and($registry->resolve(click($token)))->toBeNull();
});

it('refuses to render a callback button outside of a thread', function (): void {
    BlockKitRenderer::render(approvalCard());
})->throws(InvalidActionCallbackException::class);

it('discards a cached callback that can no longer be unserialized', function (): void {
    $factory = new class implements Factory
    {
        public function store($name = null): Repository
        {
            return new Repository(new class extends ArrayStore
            {
                public function get($key): never
                {
                    throw new TypeError('Cannot assign __PHP_Incomplete_Class to property');
                }
            });
        }
    };

    $registry = new CallbackRegistry(new ThreadCoordinator($factory), app(ThreadContext::class));

    expect($registry->resolve(click('__cb:stale-token')))->toBeNull();
});

it('does not resolve a single use callback the cache no longer held', function (): void {
    $repository = new Repository(new class extends ArrayStore
    {
        public function forget($key): bool
        {
            parent::forget($key);

            return false;
        }
    });

    $factory = new class($repository) implements Factory
    {
        public function __construct(protected Repository $repository) {}

        public function store($name = null): Repository
        {
            return $this->repository;
        }
    };

    $registry = new CallbackRegistry(new ThreadCoordinator($factory), app(ThreadContext::class));

    $card = app(ThreadContext::class)->for(threadId(), fn (): Card => $registry->prepare(
        Card::make('Approval')->withChildren(Actions::make(
            Button::make('approve')->withValue('order-123')->withCallbackUrl('https://hooks.example.com/approval')->once(),
        )),
    ));

    $token = (string) $card->children()[0]->children()[0]->value();

    expect($registry->resolve(click($token)))->toBeNull();
});
