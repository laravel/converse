<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers\Web;

use Generator;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Drivers\Web\WebChatOptions;
use Laravel\Converse\Drivers\Web\WebThreadSnapshot;
use Laravel\Converse\Http\Requests\Web\WebChatStreamRequest;
use Laravel\Converse\Runs\TurnEvents;
use Laravel\Converse\RunState;
use Laravel\Converse\Thread;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WebChatStreamController
{
    public function __construct(
        protected RunStore $runs,
        protected WebThreadSnapshot $snapshots,
    ) {}

    public function __invoke(WebChatStreamRequest $request): StreamedResponse
    {
        if ($request->hasSession()) {
            $request->session()->save();
        }

        return $this->stream($request->driver()->options(), $this->events($request));
    }

    /**
     * @return Generator<int, string>
     */
    protected function events(WebChatStreamRequest $request): Generator
    {
        $thread = $request->thread();
        $offset = $request->offset();

        if ($this->wasPruned($thread, $offset)) {
            $offset = yield from $this->snapshot($thread);
        }

        if (! $request->following()) {
            yield from $this->catchUp($thread, $offset);

            return;
        }

        yield from $this->follow($request->driver()->options(), $thread, $offset);
    }

    protected function wasPruned(Thread $thread, int $offset): bool
    {
        $firstSequence = $this->runs->firstAvailableSequence($thread);

        if ($firstSequence === null) {
            return max($offset, 0) < $this->runs->threadSequence($thread);
        }

        return max($offset, 0) < $firstSequence - 1;
    }

    /**
     * @return Generator<int, string, mixed, int>
     */
    protected function snapshot(Thread $thread): Generator
    {
        $snapshot = $this->snapshots->for($thread);

        yield $this->event($snapshot['offset'], ['type' => 'MESSAGES_SNAPSHOT', 'messages' => $snapshot['messages']]);

        if ($snapshot['interrupts'] !== []) {
            yield $this->event($snapshot['offset'], TurnEvents::runFinished($thread->id(), (string) Str::uuid7(), $snapshot['interrupts']));
        }

        return $snapshot['offset'];
    }

    /**
     * @return Generator<int, string>
     */
    protected function follow(WebChatOptions $options, Thread $thread, int $offset): Generator
    {
        $events = $this->runs->followThread(
            $thread,
            $offset,
            pollMilliseconds: $options->pollMilliseconds(),
            idleMilliseconds: $options->followWindowMilliseconds(),
            heartbeatMilliseconds: $options->heartbeatMilliseconds(),
        );

        foreach ($events as $event) {
            yield $event === null ? $this->heartbeat() : $this->event($event['sequence'], $event['payload']);
        }

        yield $this->endOfStream($events->getReturn());
    }

    /**
     * @return Generator<int, string>
     */
    protected function catchUp(Thread $thread, int $offset): Generator
    {
        $live = $this->runs->liveRun($thread) instanceof RunState;
        $lastSequence = $this->runs->threadSequence($thread);

        foreach ($this->eventsUpTo($thread, $offset, $lastSequence) as $event) {
            yield $this->event($event['sequence'], $event['payload']);
        }

        yield $this->endOfStream([
            'reason' => 'up-to-date',
            'offset' => max($offset, $lastSequence),
            'live' => $live,
        ]);
    }

    /**
     * @return Generator<int, array{sequence: int, payload: array<mixed>}>
     */
    protected function eventsUpTo(Thread $thread, int $offset, int $lastSequence): Generator
    {
        while ($offset < $lastSequence) {
            $events = $this->runs->readThread($thread, $offset);

            if ($events === []) {
                return;
            }

            yield from $events;

            $offset = $events[array_key_last($events)]['sequence'];
        }
    }

    /**
     * @param  array<mixed>  $payload
     */
    protected function event(int $sequence, array $payload): string
    {
        return "id: {$sequence}\n".$this->data($payload);
    }

    protected function heartbeat(): string
    {
        return ": ping\n\n";
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function endOfStream(array $payload): string
    {
        return "event: converse-stream-end\n".$this->data($payload);
    }

    /**
     * @param  array<mixed>  $payload
     */
    protected function data(array $payload): string
    {
        return 'data: '.json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)."\n\n";
    }

    /**
     * @param  Generator<int, string>  $events
     */
    protected function stream(WebChatOptions $options, Generator $events): StreamedResponse
    {
        set_time_limit(0);

        $untilDisconnected = LazyCollection::make(fn (): Generator => yield from $events)
            ->takeUntil(fn (): bool => connection_aborted() === 1);

        return response()->stream(fn (): Generator => yield from $untilDisconnected, headers: [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Converse-Follow-Window-Milliseconds' => (string) $options->followWindowMilliseconds(),
        ]);
    }
}
