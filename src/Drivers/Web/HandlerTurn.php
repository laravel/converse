<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Illuminate\Container\Container;
use Illuminate\Support\Str;
use Laravel\Converse\Bot;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\Turn;
use Laravel\Converse\Exceptions\DuplicateMessageException;
use Laravel\Converse\Routing\EventRouter;
use Laravel\Converse\Runs\RunEventWriter;
use Laravel\Converse\Runs\TurnEvents;
use Laravel\Converse\ThreadContext;
use Throwable;

class HandlerTurn implements Turn
{
    protected bool $started = false;

    public function __construct(
        protected Bot $bot,
        protected Message|Command $event,
        protected WebDriver $driver,
        protected string $runId,
    ) {}

    /**
     * @return list<array<string, mixed>>
     *
     * @throws DuplicateMessageException
     */
    public function recordPrompt(): array
    {
        $this->store();

        return TurnEvents::message($this->eventId() ?? (string) Str::uuid7(), 'user', $this->text());
    }

    public function run(RunEventWriter $events): void
    {
        $thread = $this->event->thread();

        $events->write($this->runEvent('RUN_STARTED'));

        $this->started = true;

        $this->driver->writingTo($thread, $events, fn () => Container::getInstance()->make(ThreadContext::class)->for(
            $thread,
            fn () => Container::getInstance()->make(EventRouter::class)->route($this->bot, $this->event, $thread),
        ));

        $events->write($this->runEvent('RUN_FINISHED'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function failed(Throwable $exception): array
    {
        $error = ['type' => 'RUN_ERROR', 'message' => 'An error occurred.'];

        return $this->started ? [$error] : [$this->runEvent('RUN_STARTED'), $error];
    }

    protected function store(): void
    {
        if ($this->event instanceof Command) {
            $this->storeCommand($this->event);

            return;
        }

        $this->storeMessage($this->event);
    }

    protected function storeMessage(Message $message): void
    {
        $conversations = $this->conversations();

        if (! $conversations->appendUserMessage($this->bot->name(), $message)) {
            throw DuplicateMessageException::forMessage($message->id());
        }

        $conversations->pendingMessages($this->bot->name(), $message->thread())
            ->filter(fn (Message $pending): bool => $pending->id() === $message->id())
            ->each(fn (Message $pending) => $conversations->completeUserMessage($this->bot->name(), $pending));
    }

    protected function storeCommand(Command $command): void
    {
        if (! $this->conversations()->storeCommand($this->bot->name(), $command)) {
            throw DuplicateMessageException::forMessage($command->eventId());
        }
    }

    protected function eventId(): ?string
    {
        return $this->event instanceof Command ? $this->event->eventId() : $this->event->id();
    }

    protected function text(): string
    {
        return $this->event instanceof Command
            ? trim('/'.$this->event->command().' '.$this->event->text())
            : $this->event->text();
    }

    protected function conversations(): ConversationStore
    {
        return Container::getInstance()->make(ConversationStore::class);
    }

    /**
     * @return array<string, mixed>
     */
    protected function runEvent(string $type): array
    {
        return ['type' => $type, 'threadId' => $this->event->thread()->id(), 'runId' => $this->runId];
    }
}
