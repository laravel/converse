<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Sleep;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\ThreadEvent;
use Laravel\Converse\Runs\TurnEvents;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;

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
 * @return array{events: list<array{id: string, payload: array<string, mixed>}>, end: array<string, mixed>|null}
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
    config()->set('converse.connections.web.poll_milliseconds', 1);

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
    config()->set('converse.connections.web.poll_milliseconds', 250);
    config()->set('converse.connections.web.heartbeat_seconds', $heartbeatSeconds);

    liveRunWithEvents(1);

    Sleep::fake(syncWithCarbon: true);

    $content = $this->get('/converse/support/web/thread-1/stream?offset=1')->streamedContent();

    expect(substr_count($content, ": ping\n\n"))->toBe($pings)
        ->and($content)->toEndWith('data: {"reason":"up-to-date","offset":1,"live":true}'."\n\n");
})->with([
    'every second' => [1, 2],
    'disabled' => [0, 0],
]);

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

it('reads on from an offset right before the first event kept', function (): void {
    liveRunWithEvents(2, finish: true);
    liveRunWithEvents(2, finish: true, runId: 'run-2');

    ThreadEvent::query()->where('run_id', 'run-1')->delete();

    expect(collect(readStream('?offset=2&follow=0')['events'])->pluck('id')->all())->toBe(['3', '4']);
});

it('resumes from the id a reconnecting event source sends', function (): void {
    liveRunWithEvents(3, finish: true);

    $response = $this->get('/converse/support/web/thread-1/stream?follow=0', ['Last-Event-ID' => '2']);

    expect($response->streamedContent())->toContain('id: 3')->not->toContain('id: 2');
});

it('refuses an offset that is not a position', function (string $offset): void {
    $this->getJson('/converse/support/web/thread-1/stream?offset='.$offset)->assertUnprocessable()->assertJsonValidationErrors('offset');
})->with(['not a number' => 'abc', 'before the start' => '-2']);

it('never streams a thread id in the internal form', function (): void {
    $this->get('/converse/support/web/'.rawurlencode('user:7').'/stream')->assertNotFound();
});

it('rejects a guest', function (): void {
    $this->app['auth']->forgetGuards();

    $this->get('/converse/support/web/thread-1/stream')->assertUnauthorized();
});

it('hands a reloaded page the offset to follow on from', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    Converse::agent('memory', PersistentMemoryAgent::class)->connection('web');

    postWebTurn('hi', 'memory');

    $thread = webThread(7, bot: 'memory');
    $chat = Converse::chat('memory');

    expect($chat['threadId'])->toBe('thread-1')
        ->and($chat['offset'])->toBe($this->runs->threadSequence($thread))
        ->and($chat['streamEndpoint'])->toBe('/converse/memory/web/:thread/stream')
        ->and($chat)->not->toHaveKey('resume');

    $this->runs->claim($thread, 'run-live', 30);

    expect(Converse::chat('memory')['offset'])->toBe($chat['offset']);

    $this->runs->appendPrompt('run-live', 'm2', TurnEvents::message('m2', 'user', 'again'));

    expect(Converse::chat('memory')['offset'])->toBe($chat['offset']);
});

it('continues a reload from the payload offset without replaying the transcript', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    Converse::agent('memory', PersistentMemoryAgent::class)->connection('web');

    postWebTurn('hi', 'memory');

    $chat = Converse::chat('memory');
    $stream = serverSentEvents($this->get("/converse/memory/web/thread-1/stream?offset={$chat['offset']}&follow=0"));

    expect(collect($chat['messages'])->pluck('content')->all())->toBe(['hi', 'Hello!'])
        ->and($stream['events'])->toBeEmpty()
        ->and($stream['end'])->toBe(['reason' => 'up-to-date', 'offset' => $chat['offset'], 'live' => false]);
});

it('snapshots a pruned offset and continues with the live run', function (): void {
    liveRunWithEvents(2, finish: true);
    liveRunWithEvents(2, runId: 'run-2');

    ThreadEvent::query()->where('run_id', 'run-1')->delete();

    $stream = readStream('?offset=-1&follow=0');

    expect(collect($stream['events'])->pluck('id')->all())->toBe(['2', '3', '4'])
        ->and($stream['events'][0]['payload'])->toBe(['type' => 'MESSAGES_SNAPSHOT', 'messages' => []])
        ->and($stream['events'][1]['payload'])->toBe(['type' => 'EVENT', 'run' => 'run-2', 'index' => 1])
        ->and($stream['end'])->toBe(['reason' => 'up-to-date', 'offset' => 4, 'live' => true]);
});
