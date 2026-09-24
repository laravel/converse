<?php

declare(strict_types=1);

namespace Laravel\Converse\Concurrency;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Collection;
use Laravel\Converse\Bot;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Exceptions\SteeredException;
use Laravel\Converse\Jobs\ProcessPendingMessages;
use Laravel\Converse\Routing\EventRouter;
use Laravel\Converse\Thread;
use Throwable;

class ConcurrencyManager
{
    public const int SETTLE_SECONDS = 1;

    public const int SETTLE_LIMIT = 10;

    protected const string FAILURE_MESSAGE = 'Something went wrong while handling that message.';

    public function __construct(
        protected BotRegistrar $registrar,
        protected ThreadCoordinator $coordinator,
        protected ConversationStore $conversations,
        protected EventRouter $router,
        protected Dispatcher $bus,
    ) {}

    public function dispatch(Bot $bot, Message|MessageUpdated|MessageDeleted|Action|Reaction|Command $event): void
    {
        if (! $event instanceof Message) {
            $this->process($bot, $event);

            return;
        }

        $this->enqueue($bot, $event);
    }

    public function handles(Bot $bot, Message|MessageUpdated|MessageDeleted|Action|Reaction|Command $event): bool
    {
        if (! $event instanceof Message) {
            return true;
        }

        return ! $event->user()->isSelf() && $bot->listensTo($event, $this->threadFor($bot, $event));
    }

    public function enqueue(Bot $bot, Message $message): void
    {
        if (! $this->handles($bot, $message)) {
            return;
        }

        $scheduled = $this->coordinator->withConcurrencyLock($bot->name(), $message->thread(), function () use ($bot, $message): bool {
            $appended = $this->conversations->storeUserMessage($bot->name(), $message);

            if ($appended) {
                $this->coordinator->markArrival($bot->name(), $message->thread());
            }

            if ($this->coordinator->isScheduled($bot->name(), $message->thread())) {
                if ($appended && $bot->isAgentBot() && ! $message->isScheduled()) {
                    $this->coordinator->markSteered($bot->name(), $message->thread());
                }

                return false;
            }

            if (! $appended && ! $this->conversations->hasPendingMessages($bot->name(), $message->thread())) {
                return false;
            }

            $this->coordinator->markScheduled($bot->name(), $message->thread(), $bot->debounceSeconds());

            return true;
        });

        if ($scheduled !== true) {
            return;
        }

        $job = new ProcessPendingMessages($bot->name(), $message->thread());
        $debounce = $bot->debounceSeconds();

        if ($debounce > 0) {
            $job->delay($debounce);
        }

        $this->queue($bot, $message->thread(), $job);
    }

    public function processPending(string $botName, Thread $thread, int $settled): void
    {
        $bot = $this->registrar->registered($botName);

        if ($this->settling($bot, $thread, $settled)) {
            return;
        }

        $this->coordinator->withThreadLock($botName, $thread, function () use ($bot, $thread): void {
            $this->drain($bot, $thread);
        });
    }

    public function process(Bot $bot, MessageUpdated|MessageDeleted|Action|Reaction|Command $event): void
    {
        $this->coordinator->withThreadLock($bot->name(), $event->thread(), function () use ($bot, $event): void {
            if ($event->eventId() !== null && $this->coordinator->wasProcessed($event->thread()->connection(), $event->eventId(), $bot->name())) {
                return;
            }

            match (true) {
                $event instanceof MessageUpdated => $this->conversations->updateUserMessage(
                    $bot->name(),
                    $event,
                    create: $this->handles($bot, $event->message()),
                ),
                $event instanceof MessageDeleted => $this->conversations->deleteUserMessage($bot->name(), $event),
                $event instanceof Command => $this->conversations->storeCommand($bot->name(), $event),
                default => null,
            };

            $this->router->route($bot, $event, $event->thread()->forBot(
                $bot->name(),
                $event->user(),
                $event->isDirectMessage(),
            ));

            if ($event->eventId() !== null) {
                $this->coordinator->markProcessed($event->thread()->connection(), $event->eventId(), $bot->name());
            }
        });
    }

    public function release(string $bot, Thread $thread): void
    {
        $this->coordinator->clearScheduled($bot, $thread);
    }

    protected function settling(Bot $bot, Thread $thread, int $settled): bool
    {
        if ($settled >= static::SETTLE_LIMIT) {
            return false;
        }

        $resettled = $this->coordinator->withConcurrencyLock($bot->name(), $thread, function () use ($bot, $thread): bool {
            $scheduled = $this->coordinator->scheduledArrivals($bot->name(), $thread);

            if ($scheduled === null || $this->coordinator->arrivals($bot->name(), $thread) <= $scheduled) {
                return false;
            }

            $this->coordinator->markScheduled($bot->name(), $thread, $bot->debounceSeconds());

            return true;
        });

        if ($resettled !== true) {
            return false;
        }

        $this->queue($bot, $thread, new ProcessPendingMessages($bot->name(), $thread, $settled + 1)->delay(static::SETTLE_SECONDS));

        return true;
    }

    protected function queue(Bot $bot, Thread $thread, ProcessPendingMessages $job): void
    {
        try {
            $this->bus->dispatch($job);
        } catch (Throwable $throwable) {
            $this->release($bot->name(), $thread);

            throw $throwable;
        }
    }

    protected function drain(Bot $bot, Thread $thread): void
    {
        while (($batch = $this->batch($bot, $thread)) instanceof Collection) {
            $driving = $this->driving($batch);

            if ($driving === null) {
                // @codeCoverageIgnoreStart
                return;
                // @codeCoverageIgnoreEnd
            }

            [$message, $others] = $driving;

            try {
                $this->route($bot, $message, $others);
            } catch (SteeredException) {
                continue;
            } catch (Throwable $throwable) {
                $this->giveUp($bot, $message, $others);

                throw $throwable;
            }

            $this->coordinator->clearFailures($bot->name(), $thread);
            $this->complete($bot, $others->concat([$message]));
        }
    }

    /**
     * @param  Collection<int, Message>  $batch
     * @return array{Message, Collection<int, Message>}|null
     */
    protected function driving(Collection $batch): ?array
    {
        $index = $batch->reverse()->search(fn (Message $message): bool => ! $message->isScheduled());

        if ($index === false) {
            $index = $batch->keys()->last();
        }

        $message = $index === null ? null : $batch->get($index);

        return $message instanceof Message ? [$message, $batch->except([$index])->values()] : null;
    }

    /**
     * @param  Collection<int, Message>  $others
     */
    protected function giveUp(Bot $bot, Message $message, Collection $others): void
    {
        if ($this->coordinator->markFailure($bot->name(), $message->thread()) < $this->attempts()) {
            return;
        }

        $this->coordinator->clearFailures($bot->name(), $message->thread());
        $this->complete($bot, $others->concat([$message]));

        rescue(function () use ($bot, $message): void {
            $this->threadFor($bot, $message)->send(static::FAILURE_MESSAGE);
        }, report: false);
    }

    protected function attempts(): int
    {
        return max(1, (int) config('converse.processing.max_attempts'));
    }

    /**
     * @param  Collection<int, Message>  $messages
     */
    protected function complete(Bot $bot, Collection $messages): void
    {
        foreach ($messages as $message) {
            $this->conversations->completeUserMessage($bot->name(), $message);
        }
    }

    /**
     * @param  Collection<int, Message>  $others
     */
    protected function route(Bot $bot, Message $message, Collection $others): void
    {
        $this->router->route($bot, $message, $this->threadFor($bot, $message), $others);
    }

    protected function threadFor(Bot $bot, Message $message): Thread
    {
        return $message->thread()->forBot(
            $bot->name(),
            $message->user(),
            $message->isDirectMessage(),
        );
    }

    /**
     * @return Collection<int, Message>|null
     */
    protected function batch(Bot $bot, Thread $thread): ?Collection
    {
        $batch = $this->coordinator->withConcurrencyLock($bot->name(), $thread, function () use ($bot, $thread): ?Collection {
            $this->coordinator->clearSteered($bot->name(), $thread);

            $pending = $this->conversations->pendingMessages($bot->name(), $thread);

            if ($pending->isEmpty()) {
                $this->coordinator->clearScheduled($bot->name(), $thread);

                return null;
            }

            return $pending;
        });

        return $batch instanceof Collection ? $batch : null;
    }
}
