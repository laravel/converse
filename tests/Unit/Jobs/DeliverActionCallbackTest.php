<?php

declare(strict_types=1);

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Exceptions\InvalidActionCallbackException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\DeliverActionCallback;
use Laravel\Converse\Routing\CallbackRegistry;
use Laravel\Converse\Tests\Fixtures\FallbackHandler;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User;

it('signs queued action callback requests with replay and idempotency metadata', function (): void {
    config()->set('converse.callbacks.signing_secret', 'callback-secret');
    Http::fake(['203.0.113.10/*' => Http::response(status: 204)]);
    $action = new Action(
        new Thread('slack', 'C1', 'T1'),
        'approve',
        new User('U123', 'Alice'),
        'order-123',
        '1700.1',
    );

    new DeliverActionCallback('https://203.0.113.10/approval', $action, 'delivery-123')->handle();

    Http::assertSent(function ($request): bool {
        $timestamp = $request->header('Converse-Timestamp')[0];
        $nonce = $request->header('Converse-Nonce')[0];
        $signature = $request->header('Converse-Signature')[0];
        $expected = 'v1='.hash_hmac('sha256', $timestamp.'.'.$nonce.'.'.$request->body(), 'callback-secret');

        return $request->header('Converse-Delivery')[0] === 'delivery-123'
            && hash_equals($expected, $signature)
            && $request['actionId'] === 'approve'
            && $request['value'] === 'order-123'
            && $request['deliveryId'] === 'delivery-123';
    });
});

it('rejects insecure production callback destinations', function (): void {
    $action = new Action(new Thread('slack', 'C1'), 'approve', new User('U1'));

    new DeliverActionCallback('http://127.0.0.1/callback', $action, 'delivery')->handle();
})->throws(InvalidActionCallbackException::class, 'HTTPS');

it('configures callback jobs for retries and a dedicated queue', function (): void {
    config()->set('converse.callbacks.tries', 4);
    config()->set('converse.callbacks.backoff', [5, 30]);
    config()->set('converse.callbacks.queue.connection', 'redis');
    config()->set('converse.callbacks.queue.name', 'callbacks');
    $job = new DeliverActionCallback('https://example.com', new Action(new Thread('slack', 'C1'), 'go', new User('U1')), 'delivery');

    expect($job->tries())->toBe(4)
        ->and($job->backoff())->toBe([5, 30])
        ->and($job->connection)->toBe('redis')
        ->and($job->queue)->toBe('callbacks')
        ->and($job->url())->toBe('https://example.com')
        ->and($job->action()->actionId())->toBe('go')
        ->and($job->deliveryId())->toBe('delivery');
});

it('falls back to the converse queue when the callback queue is null', function (): void {
    config()->set('converse.callbacks.queue', ['connection' => null, 'name' => null]);
    config()->set('converse.queue', ['connection' => 'sqs', 'name' => 'bots']);
    $job = new DeliverActionCallback('https://example.com', new Action(new Thread('slack', 'C1'), 'go', new User('U1')), 'delivery');

    expect($job->connection)->toBe('sqs')
        ->and($job->queue)->toBe('bots');
});

it('keeps callback jobs queueable', function (): void {
    Bus::fake();
    $action = new Action(new Thread('slack', 'C1'), 'go', new User('U1'));

    DeliverActionCallback::dispatch('https://example.com', $action, 'delivery');

    Bus::assertDispatched(DeliverActionCallback::class);
});

it('reuses one delivery id when a failed action is routed again', function (): void {
    Converse::fake();
    Http::fake(['203.0.113.10/*' => Http::response(status: 500)]);

    $thread = new Thread('telegram', 'C1', 'T1');
    $card = Card::make('Deploy')->withChildren(
        Actions::make(Button::make('go')->withCallbackUrl('https://203.0.113.10/deploy')),
    );

    $card = app(ThreadContext::class)->for($thread, fn (): Card => app(CallbackRegistry::class)->prepare($card));

    $value = $card->children()[0]->children()[0]->value();
    $click = fn (string $id): Action => new Action(
        thread: $thread,
        actionId: 'go',
        user: new User('U1'),
        value: $value,
        eventId: $id,
    );

    Converse::bot('demo', FallbackHandler::class)->connection('telegram');

    FallbackHandler::$callback = null;

    foreach (['CLICK-1', 'CLICK-1', 'CLICK-2'] as $id) {
        try {
            Converse::incoming('demo', $click($id));
        } catch (RequestException) {
        }
    }

    $delivered = collect(Http::recorded())->map(fn (array $exchange): string => $exchange[0]->header('Converse-Delivery')[0]);

    expect($delivered)->toHaveCount(3)
        ->and($delivered[0])->toBe($delivered[1])
        ->and($delivered[2])->not->toBe($delivered[0]);
});

it('does not follow callback redirects into private networks', function (): void {
    Http::fake([
        '203.0.113.10/*' => Http::response(status: 302, headers: ['Location' => 'http://169.254.169.254/latest/meta-data/']),
        '169.254.169.254/*' => Http::response(status: 200),
    ]);
    $action = new Action(new Thread('slack', 'C1'), 'approve', new User('U1'));

    try {
        new DeliverActionCallback('https://203.0.113.10/approval', $action, 'delivery')->handle();
    } catch (RequestException) {
    }

    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '169.254.169.254'));
});

it('refuses a callback destination that does not resolve to a public address', function (): void {
    $action = new Action(new Thread('slack', 'C1'), 'approve', new User('U1'));

    new DeliverActionCallback('https://127.0.0.1/callback', $action, 'delivery')->handle();
})->throws(InvalidActionCallbackException::class, 'must resolve to a public IP address');

it('gives an action the platform cannot identify a fresh delivery id per click', function (): void {
    Converse::fake();
    Bus::fake([DeliverActionCallback::class]);

    $thread = new Thread('telegram', 'C1', 'T1');
    $card = Card::make('Deploy')->withChildren(
        Actions::make(Button::make('go')->withCallbackUrl('https://hooks.example.com/deploy')),
    );

    $card = app(ThreadContext::class)->for($thread, fn (): Card => app(CallbackRegistry::class)->prepare($card));

    Converse::bot('demo', FallbackHandler::class)->connection('telegram');

    FallbackHandler::$callback = null;

    $value = $card->children()[0]->children()[0]->value();
    $click = fn (): Action => new Action(thread: $thread, actionId: 'go', user: new User('U1'), value: $value);

    Converse::incoming('demo', $click());
    Converse::incoming('demo', $click());

    $delivered = Bus::dispatched(DeliverActionCallback::class)
        ->map(fn (DeliverActionCallback $job): string => $job->deliveryId());

    expect($delivered)->toHaveCount(2)
        ->and($delivered[0])->not->toBe($delivered[1]);
});

it('signs a delivery with a configured secret even when the application key is missing', function (): void {
    config()->set(['app.key' => null]);
    config()->set('converse.callbacks.signing_secret', 'callback-secret');
    Http::fake(['203.0.113.10/*' => Http::response(status: 204)]);
    $action = new Action(new Thread('slack', 'C1'), 'approve', new User('U1'));

    new DeliverActionCallback('https://203.0.113.10/approval', $action, 'delivery')->handle();

    Http::assertSent(fn ($request): bool => hash_equals(
        'v1='.hash_hmac(
            'sha256',
            $request->header('Converse-Timestamp')[0].'.'.$request->header('Converse-Nonce')[0].'.'.$request->body(),
            'callback-secret',
        ),
        $request->header('Converse-Signature')[0],
    ));
});
