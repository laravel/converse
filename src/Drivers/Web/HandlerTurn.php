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
use Laravel\Converse\Runs\RunWriters;
use Laravel\Converse\Runs\TurnEvents;
use Laravel\Converse\ThreadContext;
use Throwable;

class HandlerTurn implements Turn
{
    protected bool $started = false;

    protected ?string $promptMessageId = null;

    public function __construct(
        protected Bot $bot,
        protected Message|Command $event,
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

        $this->promptMessageId = $this->eventId() ?? (string) Str::uuid7();

        return TurnEvents::message($this->promptMessageId, 'user', $this->text());
    }

    public function promptMessageId(): ?string
    {
        return $this->promptMessageId;
    }

    public function run(RunEventWriter $events): void
    {
        $thread = $this->event->thread();
        $container = Container::getInstance();
        $writers = $container->make(RunWriters::class);
        $context = $container->make(ThreadContext::class);
        $router = $container->make(EventRouter::class);

        $events->write($this->runEvent('RUN_STARTED'));

        $this->started = true;

        $writers->writingTo($thread, $events, fn () => $context->for(
            $thread,
            fn () => $router->route($this->bot, $this->event, $thread),
        ));

        $events->write($this->runEvent('RUN_FINISHED'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function failed(Throwable $exception): array
    {
        if ($this->started) {
            return [TurnEvents::error()];
        }

        return [$this->runEvent('RUN_STARTED'), TurnEvents::error()];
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
