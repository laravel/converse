<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Generator;
use Illuminate\Support\Str;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Runs\TurnEvents;
use Laravel\Converse\RunState;
use Laravel\Converse\Thread;

class WebThreadStream
{
    public function __construct(
        protected RunStore $runs,
        protected WebThreadSnapshot $snapshots,
    ) {}

    /**
     * @return Generator<int, array{sequence: int, payload: array<mixed>}|null, mixed, array{offset: int, live: bool}>
     */
    public function open(Thread $thread, int $offset, bool $following, WebChatOptions $options): Generator
    {
        return $this->rows($thread, $offset, $this->needsSnapshot($thread, $offset), $following, $options);
    }

    protected function needsSnapshot(Thread $thread, int $offset): bool
    {
        $lastSequence = $this->runs->lastEventSequence($thread);

        if ($offset > $lastSequence) {
            return true;
        }

        $firstSequence = $this->runs->firstAvailableSequence($thread);

        if ($firstSequence === null) {
            return $offset < $lastSequence;
        }

        return $offset < $firstSequence - 1;
    }

    /**
     * @return Generator<int, array{sequence: int, payload: array<mixed>}|null, mixed, array{offset: int, live: bool}>
     */
    protected function rows(Thread $thread, int $offset, bool $needsSnapshot, bool $following, WebChatOptions $options): Generator
    {
        if ($needsSnapshot) {
            $offset = yield from $this->snapshot($thread);
        }

        if (! $following) {
            return yield from $this->catchUp($thread, $offset);
        }

        return yield from $this->follow($thread, $offset, $options);
    }

    /**
     * @return Generator<int, array{sequence: int, payload: array<mixed>}, mixed, int>
     */
    protected function snapshot(Thread $thread): Generator
    {
        $snapshot = $this->snapshots->for($thread);

        yield ['sequence' => $snapshot['offset'], 'payload' => ['type' => 'MESSAGES_SNAPSHOT', 'messages' => $snapshot['messages']]];

        if ($snapshot['interrupts'] !== []) {
            yield ['sequence' => $snapshot['offset'], 'payload' => TurnEvents::runFinished($thread->id(), (string) Str::uuid7(), $snapshot['interrupts'])];
        }

        return $snapshot['offset'];
    }

    /**
     * @return Generator<int, array{sequence: int, payload: array<mixed>}, mixed, array{offset: int, live: bool}>
     */
    protected function catchUp(Thread $thread, int $offset): Generator
    {
        $live = $this->runs->liveRun($thread) instanceof RunState;
        $lastSequence = $this->runs->lastEventSequence($thread);

        yield from $this->eventsUpTo($thread, $offset, $lastSequence);

        return ['offset' => $lastSequence, 'live' => $live];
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

            yield from array_filter($events, fn (array $event): bool => $event['sequence'] <= $lastSequence);

            $offset = $events[array_key_last($events)]['sequence'];
        }
    }

    /**
     * @return Generator<int, array{sequence: int, payload: array<mixed>}|null, mixed, array{offset: int, live: bool}>
     */
    protected function follow(Thread $thread, int $offset, WebChatOptions $options): Generator
    {
        return yield from $this->runs->followThread(
            $thread,
            $offset,
            pollMilliseconds: $options->pollMilliseconds(),
            idleMilliseconds: $options->followWindowMilliseconds(),
            heartbeatMilliseconds: $options->heartbeatMilliseconds(),
        );
    }
}
