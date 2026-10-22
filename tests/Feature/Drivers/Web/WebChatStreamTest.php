<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Drivers\Web\ChatProps;
use Laravel\Converse\Drivers\Web\WebThreadSnapshot;
use Laravel\Converse\Drivers\Web\WebThreadStream;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Http\Controllers\Web\WebChatStreamController;
use Laravel\Converse\Models\ThreadEvent;
use Laravel\Converse\Runs\TurnEvents;
use Laravel\Converse\Storage\DatabaseRunStore;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;
use Laravel\Converse\Thread;
use PHPUnit\Framework\ExpectationFailedException;
use Symfony\Component\HttpFoundation\StreamedResponse;

beforeEach(function (): void {
    Converse::agent('support', PersistentMemoryAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]));
    $this->runs = app(RunStore::class);
    $this->thread = webThread();
});

function liveRunWithEvents(int $count = 3, bool $finish = false, string $runId = 'run-1'): void
{
    $runs = app(RunStore::class);

    $runs->claim(test()->thread, $runId, 30);
    $runs->append($runId, collect(range(1, $count))->map(fn (int $index): array => ['type' => 'EVENT', 'run' => $runId, 'index' => $index])->all());

    if ($finish) {
        $runs->finish($runId, RunStatus::Completed);
    }
}

/**
 * @return array{events: list<array{id: string, payload: array<string, mixed>}>, end: array<string, mixed>}
 */
function readStream(string $query = ''): array
{
    $response = test()->get('/converse/support/web/thread-1/stream'.$query);

    $response->assertOk()
        ->assertHeader('Content-Type', 'text/event-stream; charset=utf-8')
        ->assertHeader('X-Converse-Follow-Window-Milliseconds', (string) (config('converse.connections.web.idle_timeout', 30) * 1000));

    return serverSentEvents($response);
}

it('replays the thread after the offset across runs and ends up to date', function (): void {
    liveRunWithEvents(2, finish: true);
    liveRunWithEvents(2, finish: true, runId: 'run-2');

    $stream = readStream('?offset=1&follow=0');

    expect(collect($stream['events'])->pluck('id')->all())->toBe(['2', '3', '4'])
        ->and($stream['events'][1]['payload'])->toBe(['type' => 'EVENT', 'run' => 'run-2', 'index' => 1])
        ->and($stream['end'])->toBe(['reason' => 'up-to-date', 'offset' => 4, 'live' => false]);
});

it('reads the thread from the start without an offset', function (): void {
    liveRunWithEvents(2, finish: true);

    expect(collect(readStream('?follow=0')['events'])->pluck('id')->all())->toBe(['1', '2']);
});

it('follows the thread until it goes quiet and says a run is still live', function (): void {
    config()->set('converse.connections.web.idle_timeout', 1);
    config()->set('converse.connections.web.stream_interval', 0.001);

    liveRunWithEvents(2);

    $stream = readStream();

    expect($stream['events'])->toHaveCount(2)
        ->and($stream['end'])->toBe(['reason' => 'up-to-date', 'offset' => 2, 'live' => true]);
});

it('catches up to where the thread was without waiting for more', function (): void {
    liveRunWithEvents(3);

    $stream = readStream('?offset=0&follow=0');

    expect($stream['events'])->toHaveCount(3)
        ->and($stream['end'])->toBe(['reason' => 'up-to-date', 'offset' => 3, 'live' => true]);
});

it('answers a follow at once and asks the browser to poll where the connection polls', function (): void {
    config()->set('converse.connections.web.transport', 'poll');

    Sleep::fake();

    liveRunWithEvents(2);

    $stream = readStream('?offset=0');

    expect(collect($stream['events'])->pluck('id')->all())->toBe(['1', '2'])
        ->and($stream['end'])->toBe(['reason' => 'up-to-date', 'offset' => 2, 'live' => true, 'poll' => 2000]);

    Sleep::assertNeverSlept();
});

it('answers a caught up poll with nothing new', function (): void {
    config()->set('converse.connections.web.transport', 'poll');

    liveRunWithEvents(2);

    $stream = readStream('?offset=2');

    expect($stream['events'])->toBeEmpty()
        ->and($stream['end'])->toBe(['reason' => 'up-to-date', 'offset' => 2, 'live' => true, 'poll' => 2000]);
});

it('asks the browser to poll at the interval the connection sets', function (): void {
    config()->set('converse.connections.web.transport', 'poll');
    config()->set('converse.connections.web.poll_interval', 0.5);

    liveRunWithEvents(2);

    expect(readStream('?offset=2')['end'])->toBe(['reason' => 'up-to-date', 'offset' => 2, 'live' => true, 'poll' => 500]);
});

it('polls a bot that asks to on a streaming connection', function (?float $interval, int $milliseconds): void {
    Converse::get('support')->poll($interval);

    Sleep::fake();

    liveRunWithEvents(2);

    expect(readStream('?offset=0')['end'])->toBe(['reason' => 'up-to-date', 'offset' => 2, 'live' => true, 'poll' => $milliseconds]);

    Sleep::assertNeverSlept();
})->with([
    'at the connection interval' => [null, 2000],
    'at its own interval' => [5, 5000],
    'at a fraction of a second' => [0.5, 500],
]);

it('streams a bot that asks to on a polling connection, at its own interval', function (): void {
    config()->set('converse.connections.web.transport', 'poll');
    config()->set('converse.connections.web.idle_timeout', 1);

    Converse::get('support')->stream(0.25);

    Sleep::fake(syncWithCarbon: true);

    liveRunWithEvents(2);

    expect(readStream()['end'])->toBe(['reason' => 'up-to-date', 'offset' => 2, 'live' => true]);

    Sleep::assertSleptTimes(4);
});

it('follows the transport a bot asked for last', function (): void {
    Converse::get('support')->poll(5)->stream();

    liveRunWithEvents(2, finish: true);

    expect(readStream()['end'])->toBe(['reason' => 'up-to-date', 'offset' => 2, 'live' => false]);
});

it('reads a caught up poll in five queries', function (): void {
    config()->set('converse.connections.web.transport', 'poll');

    liveRunWithEvents(2);

    $this->expectsDatabaseQueryCount(5);

    readStream('?offset=2');
});

it('ends a follow right away when no run is live', function (): void {
    Sleep::fake();

    liveRunWithEvents(2, finish: true);

    $stream = readStream('?offset=1');

    expect(collect($stream['events'])->pluck('id')->all())->toBe(['2'])
        ->and($stream['end'])->toBe(['reason' => 'up-to-date', 'offset' => 2, 'live' => false]);

    Sleep::assertNeverSlept();
});

it('follows a live run until it finishes', function (): void {
    liveRunWithEvents(2);

    Sleep::fake();
    Sleep::whenFakingSleep(function (): void {
        $this->runs->append('run-1', [TurnEvents::runFinished('thread-1', 'run-1')]);
        $this->runs->finish('run-1', RunStatus::Completed);
    });

    $stream = readStream('?offset=0');

    expect(collect($stream['events'])->pluck('id')->all())->toBe(['1', '2', '3'])
        ->and($stream['events'][2]['payload']['type'])->toBe('RUN_FINISHED')
        ->and($stream['end'])->toBe(['reason' => 'up-to-date', 'offset' => 3, 'live' => false]);

    Sleep::assertSleptTimes(1);
});

it('pings a quiet follow of a live run so a closed tab is noticed', function (int $heartbeatSeconds, int $pings): void {
    config()->set('converse.connections.web.idle_timeout', 3);
    config()->set('converse.connections.web.stream_interval', 0.25);
    config()->set('converse.connections.web.stream_heartbeat', $heartbeatSeconds);

    liveRunWithEvents(1);

    Sleep::fake(syncWithCarbon: true);

    $response = $this->get('/converse/support/web/thread-1/stream?offset=1');

    expect(collect(serverSentFrames($response))->filter(fn (string $frame): bool => $frame === ': ping'))->toHaveCount($pings)
        ->and(serverSentEvents($response))->toBe(['events' => [], 'end' => ['reason' => 'up-to-date', 'offset' => 1, 'live' => true]]);
})->with([
    'every second' => [1, 2],
    'disabled' => [0, 0],
]);

it('stops streaming once the browser disconnects', function (): void {
    liveRunWithEvents(3, finish: true);

    $this->app->bind(WebChatStreamController::class, fn (): WebChatStreamController => new class(app(WebThreadStream::class)) extends WebChatStreamController
    {
        protected int $checks = 0;

        protected function isDisconnected(): bool
        {
            return ++$this->checks > 1;
        }
    });

    $response = $this->get('/converse/support/web/thread-1/stream?offset=0&follow=0');

    expect(serverSentFrames($response))->toHaveCount(1)
        ->and(serverSentFrames($response)[0])->toStartWith("id: 1\n");
});

it('stays where the browser already is on a caught up thread', function (): void {
    liveRunWithEvents(2, finish: true);

    $stream = readStream('?offset=2&follow=0');

    expect($stream['events'])->toBeEmpty()
        ->and($stream['end'])->toBe(['reason' => 'up-to-date', 'offset' => 2, 'live' => false]);
});

it('ends a run that ran past its timeout before catching up', function (): void {
    liveRunWithEvents(1);

    $this->travel(31)->seconds();

    $stream = readStream('?offset=1&follow=0');

    expect(collect($stream['events'])->pluck('payload')->all())->toBe([TurnEvents::error()])
        ->and($stream['end'])->toBe(['reason' => 'up-to-date', 'offset' => 2, 'live' => false]);
});

it('sends the transcript as a snapshot once the offset was pruned', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    Converse::agent('memory', PersistentMemoryAgent::class)->connection('web');

    postWebTurn('hi', 'memory');

    ThreadEvent::query()->delete();

    $stream = serverSentEvents($this->get('/converse/memory/web/thread-1/stream?offset=3&follow=0'));

    expect($stream['events'])->toHaveCount(1)
        ->and($stream['events'][0]['id'])->toBe('10')
        ->and($stream['events'][0]['payload']['type'])->toBe('MESSAGES_SNAPSHOT')
        ->and(collect($stream['events'][0]['payload']['messages'])->pluck('content')->all())->toBe(['hi', 'Hello!'])
        ->and($stream['end'])->toBe(['reason' => 'up-to-date', 'offset' => 10, 'live' => false]);
});

it('sends the transcript as a snapshot when the offset is ahead of the thread', function (): void {
    liveRunWithEvents(2, finish: true);

    $stream = readStream('?offset=10&follow=0');

    expect(collect($stream['events'])->pluck('id')->all())->toBe(['2'])
        ->and($stream['events'][0]['payload'])->toBe(['type' => 'MESSAGES_SNAPSHOT', 'messages' => []])
        ->and($stream['end'])->toBe(['reason' => 'up-to-date', 'offset' => 2, 'live' => false]);
});

it('sends the transcript as a snapshot before following from an offset ahead of the thread', function (): void {
    liveRunWithEvents(2, finish: true);

    $stream = readStream('?offset=10');

    expect(collect($stream['events'])->pluck('id')->all())->toBe(['2'])
        ->and($stream['events'][0]['payload'])->toBe(['type' => 'MESSAGES_SNAPSHOT', 'messages' => []])
        ->and($stream['end'])->toBe(['reason' => 'up-to-date', 'offset' => 2, 'live' => false]);
});

it('catches up to where the thread is once its snapshot is sent', function (): void {
    liveRunWithEvents(2, finish: true);
    liveRunWithEvents(2, runId: 'run-2');

    ThreadEvent::query()->where('run_id', 'run-1')->delete();

    app()->bind(WebThreadSnapshot::class, FinishingWhileSnapshottingThreadSnapshot::class);

    $stream = readStream('?offset=0&follow=0');

    expect(collect($stream['events'])->pluck('id')->all())->toBe(['2', '3', '4', '5'])
        ->and($stream['end'])->toBe(['reason' => 'up-to-date', 'offset' => 5, 'live' => false]);
});

it('catches up only to where the thread was when the stream opened', function (): void {
    liveRunWithEvents(2);
    app()->instance(RunStore::class, new AppendingWhileReadingRunStore);

    $stream = readStream('?offset=0&follow=0');

    expect(collect($stream['events'])->pluck('id')->all())->toBe(['1', '2'])
        ->and($stream['end'])->toBe(['reason' => 'up-to-date', 'offset' => 2, 'live' => true]);
});

it('stops catching up when the thread is pruned while it reads', function (): void {
    liveRunWithEvents(2, finish: true);
    app()->instance(RunStore::class, new PruningWhileReadingRunStore);

    $stream = readStream('?offset=0&follow=0');

    expect($stream['events'])->toBeEmpty()
        ->and($stream['end'])->toBe(['reason' => 'up-to-date', 'offset' => 2, 'live' => false]);
});

it('reads on from an offset right before the first event kept', function (): void {
    liveRunWithEvents(2, finish: true);
    liveRunWithEvents(2, finish: true, runId: 'run-2');

    ThreadEvent::query()->where('run_id', 'run-1')->delete();

    expect(collect(readStream('?offset=2&follow=0')['events'])->pluck('id')->all())->toBe(['3', '4']);
});

it('resumes from the id a reconnecting event source sends', function (): void {
    liveRunWithEvents(3, finish: true);

    $response = $this->get('/converse/support/web/thread-1/stream?follow=0', ['Last-Event-ID' => '2']);

    expect(collect(serverSentEvents($response)['events'])->pluck('id')->all())->toBe(['3']);
});

it('answers with an error instead of a stream when the thread cannot be read', function (string $transport, string $query): void {
    config()->set('converse.connections.web.transport', $transport);

    app()->instance(RunStore::class, new UnreadableRunStore);

    $this->get('/converse/support/web/thread-1/stream'.$query)
        ->assertInternalServerError()
        ->assertHeaderMissing('X-Converse-Follow-Window-Milliseconds');
})->with([
    'following' => ['stream', '?offset=0'],
    'catching up' => ['stream', '?offset=0&follow=0'],
    'polling' => ['poll', '?offset=0'],
]);

it('refuses a parsed stream that does not end with the end event', function (string $content): void {
    serverSentEvents(TestResponse::fromBaseResponse(new StreamedResponse(function () use ($content): void {
        echo $content;
    })));
})->with([
    'missing' => ["id: 1\ndata: {}\n\n"],
    'not last' => ["event: converse-stream-end\ndata: {}\n\nid: 1\ndata: {}\n\n"],
])->throws(ExpectationFailedException::class);

it('refuses an offset that is not a position', function (string $offset): void {
    $this->getJson('/converse/support/web/thread-1/stream?offset='.$offset)->assertUnprocessable()->assertJsonValidationErrors('offset');
})->with(['not a number' => 'abc', 'before the start' => '-1']);

it('never streams a thread id in the internal form', function (): void {
    $this->get('/converse/support/web/'.rawurlencode('user:7').'/stream')->assertNotFound();
});

it('rejects a guest', function (): void {
    $this->app['auth']->forgetGuards();

    $this->get('/converse/support/web/thread-1/stream')->assertUnauthorized();
});

it('throttles a user following one stream too often', function (): void {
    foreach (range(1, 10) as $attempt) {
        $this->get('/converse/support/web/thread-1/stream')->assertOk();
    }

    $this->get('/converse/support/web/thread-1/stream')->assertTooManyRequests();
});

it('throttles each user and stream on its own', function (): void {
    foreach (range(1, 10) as $attempt) {
        $this->get('/converse/support/web/thread-1/stream')->assertOk();
    }

    $this->get('/converse/support/web/thread-2/stream')->assertOk();

    $this->actingAs(new GenericUser(['id' => 8]));

    $this->get('/converse/support/web/thread-1/stream')->assertOk();
});

it('throttles the user the connection resolves', function (): void {
    $id = 1;

    Converse::resolveUsersUsing(function () use (&$id): GenericUser {
        return new GenericUser(['id' => $id]);
    });

    foreach (range(1, 10) as $attempt) {
        $this->get('/converse/support/web/thread-1/stream')->assertOk();
    }

    $this->get('/converse/support/web/thread-1/stream')->assertTooManyRequests();

    $id = 2;

    $this->get('/converse/support/web/thread-1/stream')->assertOk();
});

it('does not throttle reads that do not hold a stream open', function (string $transport, string $query): void {
    config()->set('converse.connections.web.transport', $transport);

    foreach (range(1, 15) as $attempt) {
        $this->get('/converse/support/web/thread-1/stream'.$query)->assertOk();
    }
})->with([
    'catch up' => ['stream', '?follow=0'],
    'poll' => ['poll', ''],
]);

it('throttles the stream with the limiter the application defines', function (): void {
    RateLimiter::for('converse-stream', fn (): Limit => Limit::perMinute(1));

    $this->get('/converse/support/web/thread-1/stream')->assertOk();
    $this->get('/converse/support/web/thread-1/stream')->assertTooManyRequests();
});

it('hands a reloaded page the offset to follow on from', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    Converse::agent('memory', PersistentMemoryAgent::class)->connection('web');

    postWebTurn('hi', 'memory');

    $thread = webThread(7, bot: 'memory');
    $chat = Converse::chat('memory')->toArray();

    expect($chat['threadId'])->toBe('thread-1')
        ->and($chat['offset'])->toBe($this->runs->lastEventSequence($thread))
        ->and($chat['streamEndpoint'])->toBe('/converse/memory/web/:thread/stream')
        ->and($chat)->not->toHaveKey('resume');

    $this->runs->claim($thread, 'run-live', 30);

    expect(Converse::chat('memory')->toArray()['offset'])->toBe($chat['offset']);

    $this->runs->appendPrompt('run-live', 'm2', TurnEvents::message('m2', 'user', 'again'));

    expect(Converse::chat('memory')->toArray()['offset'])->toBe($chat['offset']);
});

it('continues a reload from the payload offset without replaying the transcript', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    Converse::agent('memory', PersistentMemoryAgent::class)->connection('web');

    postWebTurn('hi', 'memory');

    $chat = Converse::chat('memory')->toArray();
    $stream = serverSentEvents($this->get("/converse/memory/web/thread-1/stream?offset={$chat['offset']}&follow=0"));

    expect(collect($chat['messages'])->pluck('content')->all())->toBe(['hi', 'Hello!'])
        ->and($stream['events'])->toBeEmpty()
        ->and($stream['end'])->toBe(['reason' => 'up-to-date', 'offset' => $chat['offset'], 'live' => false]);
});

it('snapshots a pruned offset and continues with the live run', function (): void {
    liveRunWithEvents(2, finish: true);
    liveRunWithEvents(2, runId: 'run-2');

    ThreadEvent::query()->where('run_id', 'run-1')->delete();

    $stream = readStream('?offset=0&follow=0');

    expect(collect($stream['events'])->pluck('id')->all())->toBe(['2', '3', '4'])
        ->and($stream['events'][0]['payload'])->toBe(['type' => 'MESSAGES_SNAPSHOT', 'messages' => []])
        ->and($stream['events'][1]['payload'])->toBe(['type' => 'EVENT', 'run' => 'run-2', 'index' => 1])
        ->and($stream['end'])->toBe(['reason' => 'up-to-date', 'offset' => 4, 'live' => true]);
});

class AppendingWhileReadingRunStore extends DatabaseRunStore
{
    public function readThread(Thread $thread, int $after): array
    {
        $this->append('run-1', [['type' => 'EVENT', 'run' => 'run-1', 'index' => $after + 3]]);

        return parent::readThread($thread, $after);
    }
}

class FinishingWhileSnapshottingThreadSnapshot extends WebThreadSnapshot
{
    public function for(Thread $thread, int $perPage = ChatProps::PER_PAGE): array
    {
        $snapshot = parent::for($thread, $perPage);

        $this->runs->append('run-2', [['type' => 'EVENT', 'run' => 'run-2', 'index' => 3]]);
        $this->runs->finish('run-2', RunStatus::Completed);

        return $snapshot;
    }
}

class PruningWhileReadingRunStore extends DatabaseRunStore
{
    public function readThread(Thread $thread, int $after): array
    {
        ThreadEvent::query()->delete();

        return parent::readThread($thread, $after);
    }
}

class UnreadableRunStore extends DatabaseRunStore
{
    public function lastEventSequence(Thread $thread): int
    {
        throw new RuntimeException('The thread cannot be read.');
    }
}
