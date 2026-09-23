<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Web;

use Illuminate\Container\Container;
use Illuminate\Support\Str;
use Laravel\Converse\Bot;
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
        protected Message $message,
        protected WebDriver $driver,
        protected string $runId,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function recordPrompt(): array
    {
        $this->storeMessage();

        return TurnEvents::message($this->message->id() ?? (string) Str::uuid7(), 'user', $this->message->text());
    }

    public function run(RunEventWriter $events): void
    {
        $thread = $this->message->thread();

        $events->write($this->runEvent('RUN_STARTED'));

        $this->started = true;

        $this->driver->writingTo($thread, $events, fn () => Container::getInstance()->make(ThreadContext::class)->for(
            $thread,
            fn () => Container::getInstance()->make(EventRouter::class)->route($this->bot, $this->message, $thread),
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

    /**
     * @throws DuplicateMessageException
     */
    protected function storeMessage(): void
    {
        $conversations = Container::getInstance()->make(ConversationStore::class);

        if (! $conversations->appendUserMessage($this->bot->name(), $this->message)) {
            throw DuplicateMessageException::forMessage($this->message->id());
        }

        $conversations->pendingMessages($this->bot->name(), $this->message->thread())
            ->filter(fn (Message $pending): bool => $pending->id() === $this->message->id())
            ->each(fn (Message $pending) => $conversations->completeUserMessage($this->bot->name(), $pending));
    }

    /**
     * @return array<string, mixed>
     */
    protected function runEvent(string $type): array
    {
        return ['type' => $type, 'threadId' => $this->message->thread()->id(), 'runId' => $this->runId];
    }
}
