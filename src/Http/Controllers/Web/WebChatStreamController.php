<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers\Web;

use Generator;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Drivers\Web\WebDriver;
use Laravel\Converse\Drivers\Web\WebTranscript;
use Laravel\Converse\Http\Requests\Web\WebChatStreamRequest;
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

        return $this->stream($request, $this->events($request, $live, $run), $run->streamVersion ?? WebDriver::STREAM_VERSION);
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
        $requested = $request->runId();

        if ($live instanceof RunState && $requested !== null && $requested !== $live->id) {
            yield $this->end(['reason' => 'superseded', 'run' => $live->id, 'tail' => $live->lastSequence]);

            return;
        }

        if (! $run instanceof RunState || ($run !== $live && $this->logIsGone($run))) {
            yield from $this->snapshot($request->thread(), $requested, $request->lastSequence());

            return;
        }

        yield from $request->following()
            ? $this->follow($request->driver(), $run, $request->lastSequence())
            : $this->catchUp($run, $request->lastSequence());
    }

    /**
     * @return Generator<int, string>
     */
    protected function follow(WebDriver $driver, RunState $run, int $after): Generator
    {
        $events = $this->runs->follow($run->id, $after, $driver->pollMilliseconds(), $driver->followWindowMilliseconds());

        foreach ($events as $event) {
            yield $this->event($event['sequence'], $event['payload']);
        }

        ['reason' => $reason, 'lastSequence' => $lastSequence] = $events->getReturn();

        yield $reason === 'finished' ? $this->end(['reason' => 'settled']) : $this->idle($run, $lastSequence);
    }

    /**
     * @return Generator<int, string>
     */
    protected function snapshot(Thread $thread, ?string $runId, int $after): Generator
    {
        $sequence = max($after, 0);

        foreach ($this->transcript->snapshot($thread, $runId ?? (string) Str::uuid7()) as $event) {
            yield $this->event(++$sequence, $event);
        }

        yield $this->end(['reason' => 'settled']);
    }

    protected function logIsGone(RunState $run): bool
    {
        return $this->runs->read($run->id, -1, 1) === [];
    }

    /**
     * @return Generator<int, string>
     */
    protected function catchUp(RunState $run, int $after): Generator
    {
        $finished = $this->runs->status($run->id)->finished();
        $lastSequence = $this->runs->lastSequence($run->id);

        while ($after < $lastSequence && ($events = $this->runs->read($run->id, $after)) !== []) {
            foreach ($events as $event) {
                yield $this->event($event['sequence'], $event['payload']);

                $after = $event['sequence'];
            }
        }

        yield $finished ? $this->end(['reason' => 'settled']) : $this->idle($run, max($after, $lastSequence));
    }

    protected function idle(RunState $run, int $lastSequence): string
    {
        return $this->end(['reason' => 'idle', 'tail' => $lastSequence, 'live' => ! $this->runs->status($run->id)->finished()]);
    }

    /**
     * @param  array<mixed>  $payload
     */
    protected function event(int $sequence, array $payload): string
    {
        return "id: {$sequence}\n".'data: '.json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)."\n\n";
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function end(array $payload): string
    {
        return "event: chat-eof\n".'data: '.json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)."\n\n";
    }

    /**
     * @param  Generator<int, string>  $events
     */
    protected function stream(WebChatStreamRequest $request, Generator $events, int $streamVersion): StreamedResponse
    {
        set_time_limit(0);

        $untilDisconnected = LazyCollection::make(fn (): Generator => yield from $events)
            ->takeUntil(fn (): bool => connection_aborted() === 1);

        return response()->stream(fn (): Generator => yield from $untilDisconnected, headers: [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Chat-Stream-Version' => (string) $streamVersion,
            'X-Chat-Follow-Window-Ms' => (string) $request->driver()->followWindowMilliseconds(),
        ]);
    }
}
