<?php

declare(strict_types=1);

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Enums\MessageStatus;
use Laravel\Converse\Exceptions\RateLimitedException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\HandleInboundEvent;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Tests\Fixtures\LifecycleHandler;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    config()->set('converse.connections.telegram.bot_token', 'test-token');

    $this->handled = [];
    DirectMessageHandler::$callback = function (Message $message): void {
        $this->handled[] = $message->text();
    };
    LifecycleHandler::$callback = null;

    Converse::bot('demo', DirectMessageHandler::class)
        ->connection('telegram');
});

it('routes a webhook payload through the full pipeline', function (): void {
    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));

    expect($this->handled)->toBe(['Hello there']);
});

it('replays the Chat SDK Telegram fixture through the full pipeline', function (): void {
    $fixture = payload('telegram/chat_sdk_replay');
    config()->set('converse.connections.telegram.bot_username', $fixture['botName']);

    HandleInboundEvent::dispatchSync('demo', 'telegram', $fixture['mention']);
    HandleInboundEvent::dispatchSync('demo', 'telegram', $fixture['followUp']);

    expect($this->handled)->toBe([
        '@converse_fixture_bot hello',
        'what can you do?',
    ]);
});

it('deduplicates redelivered payloads by event id', function (): void {
    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));
    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));

    expect($this->handled)->toBe(['Hello there']);
});

it('processes the same delivery once for each bot sharing a connection', function (): void {
    Converse::bot('sales', DirectMessageHandler::class)->connection('telegram');

    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));
    HandleInboundEvent::dispatchSync('sales', 'telegram', payload('telegram/message'));

    expect($this->handled)->toBe(['Hello there', 'Hello there']);
});

it('does not collapse fake events from different connections', function (): void {
    Converse::fake();
    Converse::bot('demo')->connection('slack', 'telegram');
    $manager = app(ConcurrencyManager::class);
    $bot = Converse::bot('demo');

    $manager->dispatch($bot, Message::make(
        new Thread('slack', 'C1'),
        'Slack',
        new User('1'),
        new DateTimeImmutable,
    )->withDirectMessage()->withId('same'));
    $manager->dispatch($bot, Message::make(
        new Thread('telegram', 'C1'),
        'Telegram',
        new User('1'),
        new DateTimeImmutable,
    )->withDirectMessage()->withId('same'));

    expect($this->handled)->toBe(['Slack', 'Telegram']);
});

it('processes a later delivery for the same platform message', function (): void {
    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));
    $payload = payload('telegram/message');
    $payload['update_id'] = 100002;
    $payload['edited_message'] = $payload['message'];
    $payload['edited_message']['text'] = 'Hello again';
    $payload['edited_message']['edit_date'] = 1700000060;
    unset($payload['message']);

    HandleInboundEvent::dispatchSync('demo', 'telegram', $payload);

    expect($this->handled)->toBe(['Hello there', 'Hello again']);
});

it('routes Slack lifecycle fixtures end to end and deduplicates redeliveries', function (): void {
    config()->set('converse.connections.slack.bot_token', 'test-token');
    $handled = [];
    LifecycleHandler::$callback = function (string $route, MessageUpdated|MessageDeleted $event) use (&$handled): void {
        $handled[] = [$route, $event::class, $event->thread()->id()];
    };
    Converse::bot('lifecycle', LifecycleHandler::class)->connection('slack');

    HandleInboundEvent::dispatchSync('lifecycle', 'slack', payload('slack/message_changed'));
    HandleInboundEvent::dispatchSync('lifecycle', 'slack', payload('slack/message_changed'));
    HandleInboundEvent::dispatchSync('lifecycle', 'slack', payload('slack/message_deleted'));

    expect($handled)->toBe([
        ['updated', MessageUpdated::class, '1700000000.000100'],
        ['deleted', MessageDeleted::class, '1700000000.000100'],
    ]);
});

it('routes a Slack tombstone as a deletion and keeps the original text', function (): void {
    config()->set('converse.connections.slack.bot_token', 'test-token');
    $handled = [];
    LifecycleHandler::$callback = function (string $route, BotEvent $event) use (&$handled): void {
        $handled[] = [$route, $event::class];
    };
    Converse::bot('lifecycle', LifecycleHandler::class)->connection('slack');

    HandleInboundEvent::dispatchSync('lifecycle', 'slack', payload('slack/channel_message'));

    expect(MessageModel::query()->where('role', 'user')->sole()->getAttribute('text'))->toBe('deploy api to production');

    HandleInboundEvent::dispatchSync('lifecycle', 'slack', payload('slack/message_tombstone'));

    $row = MessageModel::withTrashed()->where('role', 'user')->sole();

    expect($handled)->toContain(['deleted', MessageDeleted::class])
        ->and($handled)->not->toContain(['updated', MessageUpdated::class])
        ->and($row->getAttribute('text'))->toBe('deploy api to production')
        ->and($row->getAttribute('deleted_at'))->not->toBeNull();
});

it('marks an event processed only after its handler succeeds', function (): void {
    DirectMessageHandler::$callback = function (): void {
        throw new RuntimeException('failed');
    };

    expect(fn () => HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message')))
        ->toThrow(RuntimeException::class, 'failed');

    DirectMessageHandler::$callback = function (Message $message): void {
        $this->handled[] = $message->text();
    };

    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));

    expect($this->handled)->toBe(['Hello there']);
});

it('releases a rate limited event until the platform allows it', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);
    LifecycleHandler::$callback = function (): void {
        throw rateLimited(45);
    };
    Converse::bot('lifecycle', LifecycleHandler::class)->connection('telegram');

    $job = new HandleInboundEvent('lifecycle', 'telegram', payload('telegram/callback_query'))->withFakeQueueInteractions();

    app()->call($job->handle(...));

    $job->assertReleased(delay: 45);
    $job->assertNotFailed();
});

it('fails a rate limited event on its last attempt', function (): void {
    config()->set('converse.processing.max_attempts', 2);

    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);
    LifecycleHandler::$callback = function (): void {
        throw rateLimited(45);
    };
    Converse::bot('lifecycle', LifecycleHandler::class)->connection('telegram');

    $job = new HandleInboundEvent('lifecycle', 'telegram', payload('telegram/callback_query'))->withFakeQueueInteractions();
    $job->job->attempts = 2;

    app()->call($job->handle(...));

    $job->assertFailedWith(RateLimitedException::class);
    $job->assertNotReleased();
});

it('fails the inbound job on its first exception while allowing rate limited attempts', function (): void {
    config()->set('converse.processing.max_attempts', 4);

    $queue = new class extends SyncQueue
    {
        public function payloadFor(object $job): array
        {
            return json_decode($this->createPayload($job, ''), true);
        }
    };
    $queue->setContainer(app());

    expect($queue->payloadFor(new HandleInboundEvent('demo', 'telegram', [])))
        ->toMatchArray(['maxTries' => 4, 'maxExceptions' => 1]);
});

it('fails a rate limited event at once on the sync queue', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);
    $attempts = 0;
    LifecycleHandler::$callback = function () use (&$attempts): void {
        $attempts++;

        throw rateLimited(45);
    };
    Converse::bot('lifecycle', LifecycleHandler::class)->connection('telegram');

    expect(fn () => HandleInboundEvent::dispatchSync('lifecycle', 'telegram', payload('telegram/callback_query')))
        ->toThrow(RateLimitedException::class)
        ->and($attempts)->toBe(1);
});

it('keeps handling messages for other bots sharing the thread', function (): void {
    Converse::bot('sales', DirectMessageHandler::class)->connection('telegram');

    app(ThreadCoordinator::class)->withThreadLock(new Thread('telegram', '12345')->withBot('demo'), function (): void {
        HandleInboundEvent::dispatchSync('sales', 'telegram', payload('telegram/message'));
    });

    expect($this->handled)->toBe(['Hello there']);
});

it('handles messages that arrive while a handler is running', function (): void {
    $thread = new Thread('telegram', '12345');
    $manager = app(ConcurrencyManager::class);
    $bot = Converse::bot('demo');

    DirectMessageHandler::$callback = function (Message $message) use ($bot, $manager, $thread): void {
        $this->handled[] = $message->text();

        if ($message->text() === 'First') {
            $manager->dispatch($bot, Message::make($thread, 'Second', new User('1'), new DateTimeImmutable)->withDirectMessage()->withId('2'));
        }
    };

    $manager->dispatch($bot, Message::make($thread, 'First', new User('1'), new DateTimeImmutable)->withDirectMessage()->withId('1'));

    expect($this->handled)->toBe(['First', 'Second'])
        ->and(MessageModel::query()->where('external_id', '1')->sole()->status)->toBe(MessageStatus::Completed)
        ->and(MessageModel::query()->where('external_id', '2')->sole()->status)->toBe(MessageStatus::Completed);
});

it('never handles a message twice on a later delivery', function (): void {
    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));
    HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message'));

    expect($this->handled)->toBe(['Hello there']);
});

it('releases the thread lock after a handler fails', function (): void {
    DirectMessageHandler::$callback = function (): void {
        throw new RuntimeException('failed');
    };

    expect(fn () => HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/message')))
        ->toThrow(RuntimeException::class, 'failed')
        ->and(app(ThreadCoordinator::class)->withThreadLock(new Thread('telegram', '12345')->withBot('demo'), fn (): bool => true))->toBeTrue();
});

it('waits for the thread lock instead of dropping other events', function (): void {
    config()->set('converse.processing.lock_wait', 0);

    [$action] = iterator_to_array(Converse::connection('telegram')->events(payload('telegram/callback_query')));
    app(ThreadCoordinator::class)->withThreadLock($action->thread()->withBot('demo'), function (): void {
        expect(fn () => HandleInboundEvent::dispatchSync('demo', 'telegram', payload('telegram/callback_query')))
            ->toThrow(LockTimeoutException::class);
    });
});

it('bounds the inbound job with the configured timeout', function (): void {
    config()->set('converse.processing.timeout', 120);

    expect(new HandleInboundEvent('demo', 'telegram', [])->timeout)->toBe(120);

    config()->set('converse.processing.timeout', '120');

    expect(new HandleInboundEvent('demo', 'telegram', [])->timeout)->toBe(120);
});

it('never stages an attachment for a message the bot does not route', function (): void {
    Http::fake();

    $payload = payload('telegram/message');
    $payload['message']['chat'] = ['id' => -1001234567890, 'type' => 'supergroup', 'title' => 'Ops'];
    $payload['message']['text'] = 'deploying now';
    $payload['message']['photo'] = [['file_id' => 'PHOTO', 'file_size' => 10]];

    HandleInboundEvent::dispatchSync('demo', 'telegram', $payload);

    expect($this->handled)->toBeEmpty()
        ->and(MessageModel::query()->count())->toBe(0);

    Http::assertNothingSent();
});

/**
 * @return array<string, mixed>
 */
function editedMessageWithFile(): array
{
    $payload = payload('slack/message_changed');

    $payload['event']['message']['files'] = [[
        'id' => 'F1',
        'name' => 'notes.txt',
        'mimetype' => 'text/plain',
        'url_private' => 'https://files.slack.com/files-pri/T1-F1/notes.txt',
    ]];

    return $payload;
}

it('never stages an attachment for an edit the bot does not route', function (): void {
    Http::fake();

    config()->set('converse.connections.slack.bot_token', 'test-token');

    Converse::bot('channels', DirectMessageHandler::class)->connection('slack');

    HandleInboundEvent::dispatchSync('channels', 'slack', editedMessageWithFile());

    expect(MessageModel::query()->count())->toBe(0);

    Http::assertNothingSent();
});

it('stages an attachment for an edit the bot routes', function (): void {
    Storage::fake('attachments');
    Http::fake(['files.slack.com/*' => Http::response('hello world')]);

    config()->set('converse.attachments.disk', 'attachments');
    config()->set('converse.connections.slack.bot_token', 'test-token');

    Converse::bot('lifecycle', LifecycleHandler::class)->connection('slack');

    HandleInboundEvent::dispatchSync('lifecycle', 'slack', editedMessageWithFile());

    expect(Storage::disk('attachments')->allFiles())->toHaveCount(2);
});
