<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Str;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\Run;
use Laravel\Converse\Models\RunEvent;
use Laravel\Converse\Tests\Fixtures\PersistentMemoryAgent;
use Laravel\Converse\Tests\Fixtures\SupportAgent;

beforeEach(function (): void {
    Converse::agent('support', SupportAgent::class)->connection('web');

    $this->actingAs(new GenericUser(['id' => 7]));
    $this->runs = app(RunStore::class);
    $this->thread = webThread();
});

function liveRunWithEvents(int $count = 3, bool $finish = false): void
{
    $runs = app(RunStore::class);

    $runs->claim(test()->thread, 'run-1', 1, 30);
    $runs->append('run-1', collect(range(1, $count))->map(fn (int $index): array => ['type' => 'EVENT', 'index' => $index])->all());

    if ($finish) {
        $runs->finish('run-1', RunStatus::Completed);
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
        ->assertHeader('X-Chat-Stream-Version', '1')
        ->assertHeader('X-Chat-Follow-Window-Ms', (string) (config('converse.connections.web.idle_timeout', 30) * 1000));

    $events = [];
    $end = null;

    foreach (explode("\n\n", trim($response->streamedContent())) as $chunk) {
        $data = json_decode(Str::after($chunk, 'data: '), true);

        if (str_starts_with($chunk, 'event: chat-eof')) {
            $end = $data;

            continue;
        }

        $events[] = ['id' => Str::between($chunk, 'id: ', "\n"), 'payload' => $data];
    }

    return ['events' => $events, 'end' => $end];
}

it('replays a finished run from the cursor and ends it as settled', function (): void {
    liveRunWithEvents(3, finish: true);

    $stream = readStream('?run=run-1&after=1');

    expect(collect($stream['events'])->pluck('id')->all())->toBe(['2', '3'])
        ->and($stream['events'][0]['payload'])->toBe(['type' => 'EVENT', 'index' => 2])
        ->and($stream['end'])->toBe(['reason' => 'settled']);
});

it('rejoins the live run from the top after a reload', function (): void {
    liveRunWithEvents(2);
    $this->runs->finish('run-1', RunStatus::Completed);
    $this->runs->claim($this->thread, 'run-2', 1, 30);
    $this->runs->append('run-2', [['type' => 'RUN_STARTED']]);
    $this->runs->finish('run-2', RunStatus::Completed);

    expect(readStream('?run=run-2')['events'])->toHaveCount(1);
});

it('follows the live run until it goes quiet and says it is still live', function (): void {
    config()->set('converse.connections.web.idle_timeout', 1);
    config()->set('converse.connections.web.poll_milliseconds', 1);

    liveRunWithEvents(2);

    $stream = readStream();

    expect($stream['events'])->toHaveCount(2)
        ->and($stream['end'])->toBe(['reason' => 'idle', 'tail' => 2, 'live' => true]);
});

it('catches up to where the log was without waiting for more', function (): void {
    liveRunWithEvents(3);

    $stream = readStream('?run=run-1&after=0&follow=0');

    expect($stream['events'])->toHaveCount(3)
        ->and($stream['end'])->toBe(['reason' => 'idle', 'tail' => 3, 'live' => true]);
});

it('catches up on a finished run and ends it as settled', function (): void {
    liveRunWithEvents(2, finish: true);

    expect(readStream('?run=run-1&follow=0')['end'])->toBe(['reason' => 'settled']);
});

it('points a browser following an old run at the live one', function (): void {
    liveRunWithEvents(4);

    $stream = readStream('?run=old-run&after=9');

    expect($stream['events'])->toBeEmpty()
        ->and($stream['end'])->toBe(['reason' => 'superseded', 'run' => 'run-1', 'tail' => 4]);
});

it('sends the transcript as a snapshot when the thread has no run', function (): void {
    $stream = readStream();

    expect(collect($stream['events'])->pluck('payload.type')->all())->toBe(['RUN_STARTED', 'MESSAGES_SNAPSHOT', 'RUN_FINISHED'])
        ->and(collect($stream['events'])->pluck('id')->all())->toBe(['1', '2', '3'])
        ->and($stream['events'][1]['payload']['messages'])->toBe([])
        ->and($stream['events'][0]['payload']['threadId'])->toBe('thread-1')
        ->and($stream['end'])->toBe(['reason' => 'settled']);
});

it("sends the transcript as a snapshot once a finished run's log is gone", function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    Converse::agent('memory', PersistentMemoryAgent::class)->connection('web');

    $sent = $this->post('/converse/memory/web', ['threadId' => 'thread-1', 'messages' => [['id' => 'm1', 'role' => 'user', 'content' => 'hi']]]);

    RunEvent::query()->delete();

    $response = $this->get("/converse/memory/web/thread-1/stream?run={$sent->json('runId')}&after=5");
    $chunks = collect(explode("\n\n", trim($response->streamedContent())));
    $snapshot = json_decode(Str::after($chunks[1], 'data: '), true);

    expect($chunks[0])->toStartWith('id: 6')
        ->and($snapshot['type'])->toBe('MESSAGES_SNAPSHOT')
        ->and(collect($snapshot['messages'])->pluck('content')->all())->toBe(['hi', 'Hello!'])
        ->and(json_decode(Str::after($chunks[0], 'data: '), true)['runId'])->toBe($sent->json('runId'))
        ->and($chunks->last())->toContain('"reason":"settled"');
});

it('resumes from the id a reconnecting event source sends', function (): void {
    liveRunWithEvents(3, finish: true);

    $response = $this->get('/converse/support/web/thread-1/stream?run=run-1', ['Last-Event-ID' => '2']);

    expect($response->streamedContent())->toContain('id: 3')->not->toContain('id: 2');
});

it('refuses a run that does not exist or belongs to another thread', function (): void {
    $this->runs->claim(webThread(8), 'someone-else', 1, 30);

    $this->getJson('/converse/support/web/thread-1/stream?run=someone-else')->assertNotFound();
    $this->getJson('/converse/support/web/thread-1/stream?run=missing')->assertNotFound();
});

it('refuses a cursor that is not a number', function (): void {
    $this->getJson('/converse/support/web/thread-1/stream?after=abc')->assertUnprocessable()->assertJsonValidationErrors('after');
});

it('never streams a thread id in the internal form', function (): void {
    $this->get('/converse/support/web/'.rawurlencode('user:7').'/stream')->assertNotFound();
});

it('rejects a guest', function (): void {
    $this->app['auth']->forgetGuards();

    $this->get('/converse/support/web/thread-1/stream')->assertUnauthorized();
});

it('hands a reloaded page the live run to rejoin', function (): void {
    PersistentMemoryAgent::fake(['Hello!']);

    Converse::agent('memory', PersistentMemoryAgent::class)->connection('web');

    $this->post('/converse/memory/web', ['threadId' => 'thread-1', 'messages' => [['id' => 'm1', 'role' => 'user', 'content' => 'hi']]]);

    expect(Converse::chat('memory')['resume'])->toBeNull();

    $this->runs->claim(webThread(7, bot: 'memory'), 'run-live', 1, 30);

    $chat = Converse::chat('memory');

    expect($chat['threadId'])->toBe('thread-1')
        ->and($chat['resume'])->toBe(['threadId' => 'thread-1', 'runId' => 'run-live'])
        ->and($chat['streamEndpoint'])->toBe('/converse/memory/web/:thread/stream');
});

it('catches up on a log shorter than its last sequence', function (): void {
    $this->runs->claim($this->thread, 'run-1', 1, 630);
    $this->runs->append('run-1', [['type' => 'RUN_STARTED']]);
    Run::query()->whereKey('run-1')->update(['last_sequence' => 5]);

    $stream = $this->get('/converse/support/web/thread-1/stream?run=run-1&follow=0')->streamedContent();

    expect($stream)->toContain('id: 1')->toContain('"tail":5');
});
