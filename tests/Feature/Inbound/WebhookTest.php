<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Bus;
use Laravel\Converse\Actions\StageInboundAttachmentsAction;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Exceptions\BotNotRegisteredException;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\HandleInboundEvent;

beforeEach(function (): void {
    Bus::fake([HandleInboundEvent::class]);
});

it('rejects webhooks for unknown bots', function (): void {
    $this->postJson('/converse/nope/telegram', [])->assertNotFound();

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('rejects webhooks that fail verification', function (): void {
    config()->set('converse.connections.telegram.webhook_secret', 'expected');

    Converse::bot('demo')->connection('telegram');

    $this->postJson('/converse/demo/telegram', payload('telegram/message'))->assertNotFound();

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('acknowledges verified webhooks and queues the payload', function (): void {
    config()->set('converse.connections.telegram.webhook_secret', 'expected');

    Converse::bot('demo')->connection('telegram');

    $this->postJson('/converse/demo/telegram', payload('telegram/message'), [
        'X-Telegram-Bot-Api-Secret-Token' => 'expected',
    ])->assertNoContent();

    Bus::assertDispatched(
        HandleInboundEvent::class,
        fn (HandleInboundEvent $job): bool => $job->bot() === 'demo'
            && $job->chatConnection() === 'telegram'
            && $job->payload()['update_id'] === 100001,
    );
});

it('answers Slack verification challenges without dispatching a job', function (): void {
    config()->set('converse.connections.slack.webhook_secret', 'secret');

    Converse::bot('demo')->connection('slack');

    $payload = ['type' => 'url_verification', 'challenge' => 'challenge-1'];
    $content = (string) json_encode($payload);
    $timestamp = (string) time();

    $this->call('POST', '/converse/demo/slack', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_SLACK_REQUEST_TIMESTAMP' => $timestamp,
        'HTTP_X_SLACK_SIGNATURE' => 'v0='.hash_hmac('sha256', "v0:{$timestamp}:{$content}", 'secret'),
    ], $content)
        ->assertOk()
        ->assertExactJson(['challenge' => 'challenge-1']);

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('does not declare an unknown bot when an inbound job runs', function (): void {
    $job = new HandleInboundEvent('missing', 'telegram', payload('telegram/message'));

    expect(fn () => $job->handle(app(BotRegistrar::class), app(ConcurrencyManager::class), app(StageInboundAttachmentsAction::class)))
        ->toThrow(BotNotRegisteredException::class, 'Bot [missing] is not registered.')
        ->and(Converse::has('missing'))->toBeFalse();
});

it('rejects an inbound job for a connection the bot is not bound to', function (): void {
    Converse::bot('demo')->connection('slack');

    $job = new HandleInboundEvent('demo', 'telegram', payload('telegram/message'));

    expect(fn () => $job->handle(app(BotRegistrar::class), app(ConcurrencyManager::class), app(StageInboundAttachmentsAction::class)))
        ->toThrow(InvalidBotException::class, 'not bound to the [telegram] connection');
});

it('queues verified platform retries for durable deduplication', function (): void {
    config()->set('converse.connections.slack.webhook_secret', 'secret');

    Converse::bot('demo')->connection('slack');

    $content = (string) json_encode(payload('slack/app_mention'));
    $timestamp = (string) time();

    $headers = [
        'X-Slack-Request-Timestamp' => $timestamp,
        'X-Slack-Signature' => 'v0='.hash_hmac('sha256', "v0:{$timestamp}:{$content}", 'secret'),
    ];

    $this->call('POST', '/converse/demo/slack', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_SLACK_REQUEST_TIMESTAMP' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X_SLACK_SIGNATURE' => $headers['X-Slack-Signature'],
        'HTTP_X_SLACK_RETRY_NUM' => '2',
        'HTTP_X_SLACK_RETRY_REASON' => 'http_timeout',
    ], $content)->assertNoContent();

    Bus::assertDispatched(HandleInboundEvent::class);
});

it('routes each platform of a multi-driver bot through its own webhook URL', function (): void {
    config()->set('converse.connections.telegram.webhook_secret', 'expected');

    Converse::bot('demo')->connection(['slack', 'telegram']);

    $this->postJson('/converse/demo/telegram', payload('telegram/message'), [
        'X-Telegram-Bot-Api-Secret-Token' => 'expected',
    ])->assertNoContent();

    Bus::assertDispatched(
        HandleInboundEvent::class,
        fn (HandleInboundEvent $job): bool => $job->chatConnection() === 'telegram',
    );
});

it('routes two connections of the same platform through their own webhook URLs', function (): void {
    config()->set('converse.connections.telegram-hr', [
        'driver' => 'telegram',
        'bot_token' => 'hr-token',
        'webhook_secret' => 'hr-secret',
    ]);

    Converse::bot('demo')->connection(['telegram', 'telegram-hr']);

    $this->postJson('/converse/demo/telegram-hr', payload('telegram/message'), [
        'X-Telegram-Bot-Api-Secret-Token' => 'hr-secret',
    ])->assertNoContent();

    Bus::assertDispatched(
        HandleInboundEvent::class,
        fn (HandleInboundEvent $job): bool => $job->chatConnection() === 'telegram-hr',
    );
});

it('requires every webhook to name its connection in the URL', function (): void {
    Converse::bot('demo')->connection('slack');

    $this->postJson('/converse/demo', payload('slack/app_mention'))->assertNotFound();

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('rejects webhooks for a connection that is not configured', function (): void {
    Converse::bot('demo')->connection('telegram');

    $this->postJson('/converse/demo/nope', payload('telegram/message'))->assertNotFound();

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('rejects webhooks for a connection the bot is not bound to', function (): void {
    Converse::bot('demo')->connection('telegram');

    $this->postJson('/converse/demo/slack', payload('telegram/message'))->assertNotFound();

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('dispatches the job onto the configured connection and queue', function (): void {
    config()->set('converse.queue.connection', 'redis');
    config()->set('converse.queue.name', 'bots');

    $job = new HandleInboundEvent('demo', 'telegram', []);

    expect($job->connection)->toBe('redis')
        ->and($job->queue)->toBe('bots');
});

it('queues only the signed request body, ignoring query string keys', function (): void {
    config()->set('converse.connections.slack.webhook_secret', 'secret');

    Converse::bot('demo')->connection('slack');

    $content = (string) json_encode(payload('slack/app_mention'));
    $timestamp = (string) time();

    $this->call('POST', '/converse/demo/slack?command=/deploy&text=production', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_SLACK_REQUEST_TIMESTAMP' => $timestamp,
        'HTTP_X_SLACK_SIGNATURE' => 'v0='.hash_hmac('sha256', "v0:{$timestamp}:{$content}", 'secret'),
    ], $content)->assertNoContent();

    Bus::assertDispatched(
        HandleInboundEvent::class,
        fn (HandleInboundEvent $job): bool => ! Arr::hasAny($job->payload(), ['command', 'text']),
    );
});

it('queues Slack slash commands posted as form data', function (): void {
    config()->set('converse.connections.slack.webhook_secret', 'secret');

    Converse::bot('demo')->connection('slack');

    $content = http_build_query($fields = ['command' => '/status', 'text' => 'now', 'channel_id' => 'C1', 'user_id' => 'U1']);
    $timestamp = (string) time();

    $this->call('POST', '/converse/demo/slack', $fields, [], [], [
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'HTTP_X_SLACK_REQUEST_TIMESTAMP' => $timestamp,
        'HTTP_X_SLACK_SIGNATURE' => 'v0='.hash_hmac('sha256', "v0:{$timestamp}:{$content}", 'secret'),
    ], $content)->assertNoContent();

    Bus::assertDispatched(
        HandleInboundEvent::class,
        fn (HandleInboundEvent $job): bool => $job->payload()['command'] === '/status',
    );
});

it('rejects webhooks for a connection whose driver does not receive them', function (): void {
    Converse::bot('demo')->connection('terminal');

    $this->postJson('/converse/demo/terminal', ['text' => 'Hello'])->assertNotFound();

    Bus::assertNotDispatched(HandleInboundEvent::class);
});
