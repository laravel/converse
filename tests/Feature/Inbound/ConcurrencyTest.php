<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Concurrency\ThreadCoordinator;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Enums\MessageStatus;
use Laravel\Converse\Exceptions\RateLimitedException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\ProcessPendingMessages;
use Laravel\Converse\Models\Message as MessageModel;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;
use Laravel\Converse\Tests\Fixtures\SupportAgent;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    $this->fake = Converse::fake();

    $this->thread = new Thread('telegram', '12345');
    $this->handled = [];
    $this->others = [];

    DirectMessageHandler::$callback = function (Message $message): void {
        $this->handled[] = $message->text();
        $this->others[] = collect($message->others())->map(fn (Message $other): string => $other->text())->all();
    };

    $this->bot = Converse::bot('demo', DirectMessageHandler::class)->connection('telegram');

    $this->manager = app(ConcurrencyManager::class);
});

function queued(Thread $thread, string $text, string $id): Message
{
    return Message::make($thread, $text, new User('1'), new DateTimeImmutable)->withDirectMessage()->withId($id);
}

function turn(string $bot, Thread $thread): void
{
    new ProcessPendingMessages($thread->withBot($bot))->handle(test()->manager);
    new ProcessPendingMessages($thread->withBot($bot), 1)->handle(test()->manager);
}

it('retries a failing turn up to the configured attempt limit', function (): void {
    config()->set('converse.processing.max_attempts', 4);

    expect(new ProcessPendingMessages($this->thread->withBot('demo'))->tries())->toBe(4);

    config()->set('converse.processing.max_attempts', 0);

    expect(new ProcessPendingMessages($this->thread->withBot('demo'))->tries())->toBe(1);
});

it('collects queued messages into one turn', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->dispatch($this->bot, queued($this->thread, 'First', '1'));
    $this->manager->dispatch($this->bot, queued($this->thread, 'Second', '2'));
    $this->manager->dispatch($this->bot, queued($this->thread, 'Third', '3'));

    Bus::assertDispatchedTimes(ProcessPendingMessages::class, 1);

    turn('demo', $this->thread);

    expect($this->handled)->toBe(['Third'])
        ->and($this->others[0])->toBe(['First', 'Second'])
        ->and(MessageModel::query()->where('status', MessageStatus::Completed)->count())->toBe(3);
});

it('collects a batch in send order when workers append out of order', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $sent = ['First' => '1700000000.000100', 'Second' => '1700000000.000200', 'Third' => '1700000000.000300'];

    foreach (['Second', 'Third', 'First'] as $text) {
        $this->manager->dispatch($this->bot, Message::make(
            $this->thread,
            $text,
            new User('1'),
            sentAt: DateTimeImmutable::createFromFormat('U.u', $sent[$text]),
        )->withDirectMessage()->withId($sent[$text]));
    }

    turn('demo', $this->thread);

    expect($this->handled)->toBe(['Third'])
        ->and($this->others[0])->toBe(['First', 'Second']);
});

it('drains messages that arrive while a handler is running', function (): void {
    DirectMessageHandler::$callback = function (Message $message): void {
        $this->handled[] = $message->text();
        $this->others[] = collect($message->others())->map(fn (Message $other): string => $other->text())->all();

        if ($message->text() === 'First') {
            $this->manager->dispatch($this->bot, queued($this->thread, 'Second', '2'));
        }
    };

    $this->manager->dispatch($this->bot, queued($this->thread, 'First', '1'));

    expect($this->handled)->toBe(['First', 'Second'])
        ->and($this->others)->toBe([[], []]);
});

it('refuses a duplicate delivery while a queued turn is running', function (): void {
    Bus::fake([ProcessPendingMessages::class]);
    config()->set('converse.processing.lock_wait', 0);

    $duplicate = null;
    DirectMessageHandler::$callback = function (Message $message) use (&$duplicate): void {
        $this->handled[] = $message->text();

        try {
            new ProcessPendingMessages($this->thread->withBot('demo'))->handle($this->manager);
        } catch (LockTimeoutException $lockTimeoutException) {
            $duplicate = $lockTimeoutException;
        }
    };

    $this->manager->dispatch($this->bot, queued($this->thread, 'Only once', '1'));
    new ProcessPendingMessages($this->thread->withBot('demo'))->handle($this->manager);

    expect($this->handled)->toBe(['Only once'])
        ->and($duplicate)->toBeInstanceOf(LockTimeoutException::class);
});

it('delays the first turn by the configured debounce', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->dispatch($this->bot->debounce(2), queued($this->thread, 'First', '1'));

    Bus::assertDispatched(ProcessPendingMessages::class, fn (ProcessPendingMessages $job): bool => $job->delay === 2);
});

it('keeps the schedule alive for the length of a bot debounce', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->dispatch($this->bot->debounce(600), queued($this->thread, 'First', '1'));

    $this->travel(200)->seconds();

    expect(app(ThreadCoordinator::class)->isScheduled($this->thread->withBot('demo')))->toBeTrue();

    $this->travel(600)->seconds();

    expect(app(ThreadCoordinator::class)->isScheduled($this->thread->withBot('demo')))->toBeFalse();
});

it('bounds the queued turn with the configured timeout', function (): void {
    config()->set('converse.processing.timeout', 120);

    expect(new ProcessPendingMessages($this->thread->withBot('demo'))->timeout)->toBe(120);

    config()->set('converse.processing.timeout', '120');

    expect(new ProcessPendingMessages($this->thread->withBot('demo'))->timeout)->toBe(120);
});

it('schedules again after a queued turn fails', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->dispatch($this->bot, queued($this->thread, 'First', '1'));
    new ProcessPendingMessages($this->thread->withBot('demo'))->failed(null);
    $this->manager->dispatch($this->bot, queued($this->thread, 'Second', '2'));

    Bus::assertDispatchedTimes(ProcessPendingMessages::class, 2);

    new ProcessPendingMessages($this->thread->withBot('demo'))->handle($this->manager);

    expect($this->handled)->toBe(['Second'])
        ->and($this->others[0])->toBe(['First']);
});

it('releases the schedule when the job cannot be dispatched', function (): void {
    $dispatcher = Mockery::mock(Dispatcher::class);
    $dispatcher->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('queue unavailable'));
    app()->instance(Dispatcher::class, $dispatcher);

    expect(fn () => app(ConcurrencyManager::class)->dispatch($this->bot, queued($this->thread, 'First', '1')))
        ->toThrow(RuntimeException::class, 'queue unavailable')
        ->and(app(ThreadCoordinator::class)->isScheduled($this->thread->withBot('demo')))->toBeFalse();
});

it('answers the newest message of a burst and carries the rest', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    foreach (range(1, 7) as $number) {
        $this->manager->dispatch($this->bot, queued($this->thread, (string) $number, (string) $number));
    }

    Bus::assertDispatchedTimes(ProcessPendingMessages::class, 1);

    turn('demo', $this->thread);

    expect($this->handled)->toBe(['7'])
        ->and($this->others[0])->toBe(['1', '2', '3', '4', '5', '6'])
        ->and(MessageModel::query()->where('status', MessageStatus::Completed)->count())->toBe(7);
});

it('drains messages that arrive after a turn ends', function (): void {
    $this->manager->dispatch($this->bot, queued($this->thread, 'First', '1'));
    $this->manager->dispatch($this->bot, queued($this->thread, 'Second', '2'));

    expect($this->handled)->toBe(['First', 'Second']);
});

it('waits for a burst to finish landing before opening the turn', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->dispatch($this->bot, queued($this->thread, '1', '1'));
    $this->manager->dispatch($this->bot, queued($this->thread, '2', '2'));

    new ProcessPendingMessages($this->thread->withBot('demo'))->handle($this->manager);

    expect($this->handled)->toBeEmpty();

    Bus::assertDispatched(ProcessPendingMessages::class, fn (ProcessPendingMessages $job): bool => $job->settled() === 1 && $job->delay === ConcurrencyManager::SETTLE_SECONDS);

    foreach (['3', '4', '5', '6', '7'] as $text) {
        $this->manager->dispatch($this->bot, queued($this->thread, $text, $text));
    }

    new ProcessPendingMessages($this->thread->withBot('demo'), 1)->handle($this->manager);

    expect($this->handled)->toBeEmpty();

    new ProcessPendingMessages($this->thread->withBot('demo'), 2)->handle($this->manager);

    expect($this->handled)->toBe(['7'])
        ->and($this->others[0])->toBe(['1', '2', '3', '4', '5', '6']);
});

it('waits for a burst on a cache store that hands numerics back as strings', function (): void {
    $store = new class extends ArrayStore
    {
        public function get($key): mixed
        {
            $value = parent::get($key);

            return is_int($value) || is_float($value) ? (string) $value : $value;
        }
    };

    Cache::extend('numeric-string', fn (): Repository => Cache::repository($store));
    config()->set('cache.stores.numeric-string', ['driver' => 'numeric-string']);
    config()->set('converse.cache.store', 'numeric-string');

    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->dispatch($this->bot, queued($this->thread, '1', '1'));
    $this->manager->dispatch($this->bot, queued($this->thread, '2', '2'));

    new ProcessPendingMessages($this->thread->withBot('demo'))->handle($this->manager);

    expect($this->handled)->toBeEmpty();

    Bus::assertDispatched(ProcessPendingMessages::class, fn (ProcessPendingMessages $job): bool => $job->settled() === 1);
});

it('opens the turn at once for a message nothing follows', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->dispatch($this->bot, queued($this->thread, 'Only one', '1'));

    new ProcessPendingMessages($this->thread->withBot('demo'))->handle($this->manager);

    expect($this->handled)->toBe(['Only one']);

    Bus::assertDispatchedTimes(ProcessPendingMessages::class, 1);
});

it('opens the turn at once when the same message is delivered twice', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->dispatch($this->bot, queued($this->thread, 'Only one', '1'));
    $this->manager->dispatch($this->bot, queued($this->thread, 'Only one', '1'));

    new ProcessPendingMessages($this->thread->withBot('demo'))->handle($this->manager);

    expect($this->handled)->toBe(['Only one'])
        ->and(MessageModel::query()->count())->toBe(1);

    Bus::assertDispatchedTimes(ProcessPendingMessages::class, 1);
});

it('stops waiting once a thread nobody stops typing on hits the settle limit', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->dispatch($this->bot, queued($this->thread, 'First', '1'));
    $this->manager->dispatch($this->bot, queued($this->thread, 'Second', '2'));

    new ProcessPendingMessages($this->thread->withBot('demo'), ConcurrencyManager::SETTLE_LIMIT)->handle($this->manager);

    expect($this->handled)->toBe(['Second']);
});

it('does not lose a user message batched behind an echo of the bot own message', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->dispatch($this->bot, Message::make(
        $this->thread,
        'Where are we?',
        new User('1'),
        sentAt: DateTimeImmutable::createFromFormat('U.u', '1700000000.000100'),
    )->withDirectMessage()->withId('1700000000.000100'));

    $this->manager->dispatch($this->bot, Message::make(
        $this->thread,
        'Still thinking...',
        new User('B1', isBot: true, isSelf: true),
        sentAt: DateTimeImmutable::createFromFormat('U.u', '1700000000.000200'),
    )->withDirectMessage()->withId('1700000000.000200'));

    turn('demo', $this->thread);

    expect($this->handled)->toBe(['Where are we?']);
});

it('never stores an echo of the bot own message as a user message', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->dispatch($this->bot, Message::make(
        $this->thread,
        'Where are we?',
        new User('1'),
        sentAt: DateTimeImmutable::createFromFormat('U.u', '1700000000.000100'),
    )->withDirectMessage()->withId('1700000000.000100'));

    $this->manager->dispatch($this->bot, Message::make(
        $this->thread,
        'Still thinking...',
        new User('B1', isBot: true, isSelf: true),
        sentAt: DateTimeImmutable::createFromFormat('U.u', '1700000000.000200'),
    )->withDirectMessage()->withId('1700000000.000200'));

    turn('demo', $this->thread);

    expect(MessageModel::query()->where('text', 'Still thinking...')->exists())->toBeFalse()
        ->and(MessageModel::query()->where('text', 'Where are we?')->value('status'))->toBe(MessageStatus::Completed);
});

it('does not steer an agent run with an echo of the bot own message', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $bot = Converse::agent('assistant', SupportAgent::class)->connection('telegram');

    $this->manager->dispatch($bot, queued($this->thread, 'Where are we?', '1'));

    $this->manager->dispatch($bot, Message::make(
        $this->thread,
        'Still thinking...',
        new User('B1', isBot: true, isSelf: true),
        new DateTimeImmutable,
    )->withDirectMessage()->withId('2'));

    expect(app(ThreadCoordinator::class)->isSteered($this->thread->withBot('assistant')))->toBeFalse();
});

it('leaves every message of a failed batch pending', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    foreach (['First', 'Second', 'Third'] as $index => $text) {
        $this->manager->dispatch($this->bot, queued($this->thread, $text, (string) $index));
    }

    DirectMessageHandler::$callback = function (): void {
        throw new RuntimeException('handler failed');
    };

    expect(fn () => turn('demo', $this->thread))
        ->toThrow(RuntimeException::class, 'handler failed')
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(3)
        ->and(MessageModel::query()->where('status', MessageStatus::Completed)->count())->toBe(0);
});

it('redelivers a whole batch after a failed turn', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    foreach (['First', 'Second', 'Third'] as $index => $text) {
        $this->manager->dispatch($this->bot, queued($this->thread, $text, (string) $index));
    }

    $failing = DirectMessageHandler::$callback;
    DirectMessageHandler::$callback = function (): void {
        throw new RuntimeException('handler failed');
    };

    expect(fn () => turn('demo', $this->thread))->toThrow(RuntimeException::class);

    DirectMessageHandler::$callback = $failing;

    turn('demo', $this->thread);

    expect($this->handled)->toBe(['Third'])
        ->and($this->others[0])->toBe(['First', 'Second'])
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(0);
});

it('drops a batch that keeps failing and tells the thread', function (): void {
    config()->set('converse.processing.max_attempts', 2);

    $handling = DirectMessageHandler::$callback;
    DirectMessageHandler::$callback = function (): void {
        throw new RuntimeException('handler failed');
    };

    expect(fn () => Converse::incoming('demo', queued($this->thread, 'First', '1')))
        ->toThrow(RuntimeException::class)
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(1)
        ->and(fn () => Converse::incoming('demo', queued($this->thread, 'Second', '2')))->toThrow(RuntimeException::class)
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(0);

    $this->fake->assertSent('Something went wrong while handling that message.');

    DirectMessageHandler::$callback = $handling;

    Converse::incoming('demo', queued($this->thread, 'Third', '3'));

    expect($this->handled)->toBe(['Third'])
        ->and($this->others[0])->toBe([]);
});

it('forgets earlier failures once a turn succeeds', function (): void {
    config()->set('converse.processing.max_attempts', 2);

    $handling = DirectMessageHandler::$callback;
    DirectMessageHandler::$callback = function (): void {
        throw new RuntimeException('handler failed');
    };

    expect(fn () => Converse::incoming('demo', queued($this->thread, 'First', '1')))->toThrow(RuntimeException::class);

    DirectMessageHandler::$callback = $handling;

    Converse::incoming('demo', queued($this->thread, 'Second', '2'));

    expect(app(ThreadCoordinator::class)->failures($this->thread->withBot('demo')))->toBe(0);

    DirectMessageHandler::$callback = function (): void {
        throw new RuntimeException('handler failed');
    };

    expect(fn () => Converse::incoming('demo', queued($this->thread, 'Third', '3')))
        ->toThrow(RuntimeException::class)
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(1);
});

it('releases the schedule when a turn fails so a later arrival opens a new one', function (): void {
    $handling = DirectMessageHandler::$callback;
    DirectMessageHandler::$callback = function (): void {
        throw new RuntimeException('handler failed');
    };

    expect(fn () => Converse::incoming('demo', queued($this->thread, 'First', '1')))
        ->toThrow(RuntimeException::class, 'handler failed')
        ->and(app(ThreadCoordinator::class)->isScheduled($this->thread->withBot('demo')))->toBeFalse()
        ->and(MessageModel::query()->where('text', 'First')->value('status'))->toBe(MessageStatus::Pending);

    DirectMessageHandler::$callback = $handling;

    Converse::incoming('demo', queued($this->thread, 'Second', '2'));

    expect($this->handled)->toBe(['Second'])
        ->and($this->others[0])->toBe(['First'])
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(0);
});

it('redelivers a message whose text changed while the turn was running', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    DirectMessageHandler::$callback = function (Message $message): void {
        $this->handled[] = $message->text();

        if ($message->text() !== 'First') {
            return;
        }

        app(ConversationStore::class)->storeUserMessage(new MessageUpdated(Message::make(
            $this->thread->withBot('demo'),
            'First, actually',
            new User('1'),
            new DateTimeImmutable,
        )->withDirectMessage()->withId('1')->withEditedAt(new DateTimeImmutable)));
    };

    $this->manager->dispatch($this->bot, queued($this->thread, 'First', '1'));

    turn('demo', $this->thread);

    expect($this->handled)->toBe(['First', 'First, actually'])
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(0);
});

it('absorbs a message another worker inserted at the same moment', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $raced = false;

    MessageModel::creating(function (MessageModel $message) use (&$raced): void {
        if ($raced || $message->external_id !== '1') {
            return;
        }

        $raced = true;

        DB::table('converse_messages')->insert($message->getAttributes());
    });

    $this->manager->dispatch($this->bot, queued($this->thread, 'First', '1'));

    turn('demo', $this->thread);

    expect($raced)->toBeTrue()
        ->and($this->handled)->toBe(['First'])
        ->and(MessageModel::query()->where('external_id', '1')->count())->toBe(1)
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(0);
});

it('drops a deleted message from the batch without losing the rest', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->dispatch($this->bot, queued($this->thread, 'First', '1'));
    $this->manager->dispatch($this->bot, queued($this->thread, 'Second', '2'));

    $this->manager->dispatch($this->bot, new MessageDeleted(
        thread: $this->thread,
        messageId: '2',
        user: new User('1'),
        isDirectMessage: true,
    ));

    turn('demo', $this->thread);

    expect($this->handled)->toBe(['First'])
        ->and($this->others[0])->toBe([])
        ->and(MessageModel::query()->where('text', 'First')->value('status'))->toBe(MessageStatus::Completed);
});

it('never opens a turn for an echo of the bot own message', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->dispatch($this->bot, Message::make(
        $this->thread,
        'Still thinking...',
        new User('B1', isBot: true, isSelf: true),
        new DateTimeImmutable,
    )->withDirectMessage()->withId('1'));

    Bus::assertNotDispatched(ProcessPendingMessages::class);

    expect(MessageModel::query()->count())->toBe(0);
});

it('settles a message a handler rewrote', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    DirectMessageHandler::$callback = function (Message $message): void {
        $this->handled[] = $message->withText(trim($message->text()))->text();

        if (count($this->handled) > 5) {
            throw new RuntimeException('runaway drain loop');
        }
    };

    $this->manager->dispatch($this->bot, queued($this->thread, '  Hello  ', '1'));

    turn('demo', $this->thread);

    expect($this->handled)->toBe(['Hello'])
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(0);
});

it('keeps a later batch pending when an earlier one already succeeded', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    DirectMessageHandler::$callback = function (Message $message): void {
        $this->handled[] = $message->text();

        if ($message->text() === 'First') {
            $this->manager->dispatch($this->bot, queued($this->thread, 'Second', '2'));

            return;
        }

        throw new RuntimeException('second batch failed');
    };

    $this->manager->dispatch($this->bot, queued($this->thread, 'First', '1'));

    expect(fn () => turn('demo', $this->thread))
        ->toThrow(RuntimeException::class, 'second batch failed')
        ->and(MessageModel::query()->where('text', 'First')->value('status'))->toBe(MessageStatus::Completed)
        ->and(MessageModel::query()->where('text', 'Second')->value('status'))->toBe(MessageStatus::Pending);
});

it('delivers an edit that landed before the turn with the new text', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->dispatch($this->bot, queued($this->thread, 'First', '1'));

    $this->manager->dispatch($this->bot, new MessageUpdated(Message::make(
        $this->thread,
        'First edited',
        new User('1'),
        new DateTimeImmutable,
    )->withDirectMessage()->withId('1')->withEditedAt(new DateTimeImmutable)));

    turn('demo', $this->thread);

    expect($this->handled)->toBe(['First edited'])
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(0);
});

it('drains a backlog in bounded turns instead of one oversized batch', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    foreach (range(1, 52) as $index) {
        $this->manager->dispatch($this->bot, queued($this->thread, "Message {$index}", (string) $index));
    }

    turn('demo', $this->thread);

    expect($this->handled)->toBe(['Message 50', 'Message 52'])
        ->and($this->others[0])->toHaveCount(49)
        ->and($this->others[1])->toBe(['Message 51'])
        ->and(MessageModel::query()->where('status', MessageStatus::Completed)->count())->toBe(52);
});

it('queues one turn naming the bot and thread it belongs to', function (): void {
    Bus::fake([ProcessPendingMessages::class]);

    $this->manager->dispatch($this->bot, queued($this->thread, 'First', '1'));

    Bus::assertDispatched(fn (ProcessPendingMessages $job): bool => $job->thread()->bot() === 'demo'
        && $job->thread()->encode() === $this->thread->encode()
        && $job->settled() === 0);
});

it('queues a rate limited turn again once the platform allows it', function (): void {
    Bus::fake([ProcessPendingMessages::class]);
    $this->manager = app(ConcurrencyManager::class);

    $this->manager->dispatch($this->bot, queued($this->thread, 'First', '1'));

    DirectMessageHandler::$callback = function (): void {
        throw rateLimited(300);
    };

    new ProcessPendingMessages($this->thread->withBot('demo'))->handle($this->manager);

    Bus::assertDispatched(ProcessPendingMessages::class, fn (ProcessPendingMessages $job): bool => $job->delay === 300 && $job->settled() === 0);

    $this->travel(299)->seconds();

    expect(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(1)
        ->and(app(ThreadCoordinator::class)->isScheduled($this->thread->withBot('demo')))->toBeTrue()
        ->and(app(ThreadCoordinator::class)->rateLimits($this->thread->withBot('demo')))->toBe(1)
        ->and(app(ThreadCoordinator::class)->failures($this->thread->withBot('demo')))->toBe(0);

    $this->fake->assertNothingSent();
});

it('answers a rate limited turn once the limit passes', function (): void {
    Bus::fake([ProcessPendingMessages::class]);
    $this->manager = app(ConcurrencyManager::class);

    $this->manager->dispatch($this->bot, queued($this->thread, 'First', '1'));

    $handling = DirectMessageHandler::$callback;
    DirectMessageHandler::$callback = function () use ($handling): void {
        DirectMessageHandler::$callback = $handling;

        throw rateLimited(1);
    };

    new ProcessPendingMessages($this->thread->withBot('demo'))->handle($this->manager);
    new ProcessPendingMessages($this->thread->withBot('demo'))->handle($this->manager);

    expect($this->handled)->toBe(['First'])
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(0)
        ->and(app(ThreadCoordinator::class)->rateLimits($this->thread->withBot('demo')))->toBe(0);
});

it('drops a batch that stays rate limited without telling the thread', function (): void {
    config()->set('converse.processing.max_attempts', 2);
    Bus::fake([ProcessPendingMessages::class]);
    $this->manager = app(ConcurrencyManager::class);

    $this->manager->dispatch($this->bot, queued($this->thread, 'First', '1'));

    DirectMessageHandler::$callback = function (): void {
        throw rateLimited(1);
    };

    new ProcessPendingMessages($this->thread->withBot('demo'))->handle($this->manager);

    expect(fn () => new ProcessPendingMessages($this->thread->withBot('demo'))->handle($this->manager))
        ->toThrow(RateLimitedException::class)
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(0);

    $this->fake->assertNothingSent();
});

it('gives a message that joins a rate limited batch its own attempts', function (): void {
    config()->set('converse.processing.max_attempts', 2);
    Bus::fake([ProcessPendingMessages::class]);
    $this->manager = app(ConcurrencyManager::class);

    $this->manager->dispatch($this->bot, queued($this->thread, 'First', '1'));

    DirectMessageHandler::$callback = function (): void {
        throw rateLimited(1);
    };

    new ProcessPendingMessages($this->thread->withBot('demo'))->handle($this->manager);

    $this->manager->dispatch($this->bot, queued($this->thread, 'Second', '2'));

    new ProcessPendingMessages($this->thread->withBot('demo'), ConcurrencyManager::SETTLE_LIMIT)->handle($this->manager);

    expect(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(2)
        ->and(app(ThreadCoordinator::class)->rateLimits($this->thread->withBot('demo')))->toBe(1)
        ->and(fn () => new ProcessPendingMessages($this->thread->withBot('demo'), ConcurrencyManager::SETTLE_LIMIT)->handle($this->manager))->toThrow(RateLimitedException::class)
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(0);
});

it('fails a rate limited turn at once on the sync queue', function (): void {
    $attempts = 0;
    DirectMessageHandler::$callback = function () use (&$attempts): void {
        $attempts++;

        throw rateLimited(30);
    };

    expect(fn () => Converse::incoming('demo', queued($this->thread, 'First', '1')))
        ->toThrow(RateLimitedException::class)
        ->and($attempts)->toBe(1)
        ->and(MessageModel::query()->where('status', MessageStatus::Pending)->count())->toBe(1)
        ->and(app(ThreadCoordinator::class)->isScheduled($this->thread->withBot('demo')))->toBeFalse();

    $this->fake->assertNothingSent();
});
