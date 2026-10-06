<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers\Web;

use Generator;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Drivers\Web\WebChatOptions;
use Laravel\Converse\Drivers\Web\WebTranscript;
use Laravel\Converse\Http\Requests\Web\WebChatStreamRequest;
use Laravel\Converse\Runs\TurnEvents;
use Laravel\Converse\RunState;
use Laravel\Converse\Thread;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WebChatStreamController
{
    public function __construct(
        protected RunStore $runs,
        protected WebTranscript $transcript,
    ) {}

    public function __invoke(WebChatStreamRequest $request): StreamedResponse
    {
        $live = $this->runs->liveRun($request->thread());
        $run = $this->run($request, $live);

        if ($request->hasSession()) {
            $request->session()->save();
        }

        return $this->stream($request->driver()->options(), $this->events($request, $live, $run));
    }

    protected function run(WebChatStreamRequest $request, ?RunState $live): ?RunState
    {
        $requested = $request->runId();

        if ($live instanceof RunState || $requested === null) {
            return $live;
        }

        return $this->runs->findRun($request->thread(), $requested) ?? abort(404, 'The requested chat run does not exist.');
    }

    /**
     * @return Generator<int, string>
     */
    protected function events(WebChatStreamRequest $request, ?RunState $live, ?RunState $run): Generator
    {
        if ($this->isSuperseded($request, $live)) {
            yield $this->endOfStream(['reason' => 'superseded', 'runId' => $live?->id(), 'lastSequence' => $live?->lastSequence()]);

            return;
        }

        if (! $run instanceof RunState || ($run !== $live && $this->eventsWerePruned($run))) {
            yield from $this->snapshot($request->thread(), $request->runId(), $request->lastSequence());

            return;
        }

        if (! $request->following()) {
            yield from $this->catchUp($run, $request->lastSequence());

            return;
        }

        yield from $this->follow($request->driver()->options(), $run, $request->lastSequence());
    }

    protected function isSuperseded(WebChatStreamRequest $request, ?RunState $live): bool
    {
        return $live instanceof RunState && $request->runId() !== null && $request->runId() !== $live->id();
    }

    /**
     * @return Generator<int, string>
     */
    protected function follow(WebChatOptions $options, RunState $run, int $after): Generator
    {
        $events = $this->runs->follow($run->id(), $after, $options->pollMilliseconds(), $options->followWindowMilliseconds());

        foreach ($events as $event) {
            yield $this->event($event['sequence'], $event['payload']);
        }

        $end = $events->getReturn();

        if ($end['reason'] === 'finished') {
            yield $this->endOfStream(['reason' => 'finished']);

            return;
        }

        yield $this->idleEndOfStream($run, $end['lastSequence']);
    }

    /**
     * @return Generator<int, string>
     */
    protected function catchUp(RunState $run, int $after): Generator
    {
        $finished = $this->runs->status($run->id())->finished();
        $lastSequence = $this->runs->lastSequence($run->id());

        foreach ($this->eventsUpTo($run, $after, $lastSequence) as $event) {
            $after = $event['sequence'];

            yield $this->event($event['sequence'], $event['payload']);
        }

        if ($finished) {
            yield $this->endOfStream(['reason' => 'finished']);

            return;
        }

        yield $this->idleEndOfStream($run, max($after, $lastSequence));
    }

    /**
     * @return Generator<int, array{sequence: int, payload: array<mixed>}>
     */
    protected function eventsUpTo(RunState $run, int $after, int $lastSequence): Generator
    {
        while ($after < $lastSequence) {
            $events = $this->runs->read($run->id(), $after);

            if ($events === []) {
                return;
            }

            yield from $events;

            $after = $events[array_key_last($events)]['sequence'];
        }
    }

    /**
     * @return Generator<int, string>
     */
    protected function snapshot(Thread $thread, ?string $runId, int $after): Generator
    {
        $runId ??= (string) Str::uuid7();
        $state = $this->transcript->state($thread);
        $sequence = max($after, 0);

        yield $this->event(++$sequence, TurnEvents::runStarted($thread->id(), $runId));
        yield $this->event(++$sequence, ['type' => 'MESSAGES_SNAPSHOT', 'messages' => $state['messages']]);
        yield $this->event(++$sequence, TurnEvents::runFinished($thread->id(), $runId, $state['interrupts']));
        yield $this->endOfStream(['reason' => 'finished']);
    }

    protected function eventsWerePruned(RunState $run): bool
    {
        return $this->runs->read($run->id(), -1, 1) === [];
    }

    protected function idleEndOfStream(RunState $run, int $lastSequence): string
    {
        return $this->endOfStream(['reason' => 'idle', 'lastSequence' => $lastSequence, 'live' => ! $this->runs->status($run->id())->finished()]);
    }

    /**
     * @param  array<mixed>  $payload
     */
    protected function event(int $sequence, array $payload): string
    {
        return "id: {$sequence}\n".$this->data($payload);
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
