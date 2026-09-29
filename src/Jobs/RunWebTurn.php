<?php

declare(strict_types=1);

namespace Laravel\Converse\Jobs;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Laravel\Ai\AgentUserInteraction\AgentUserInteraction;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\Turn;
use Laravel\Converse\Drivers\Web\WebTurnFactory;
use Laravel\Converse\Runs\TurnRunner;
use Laravel\Converse\Thread;
use Throwable;

class RunWebTurn implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    /**
     * @param  array<string, mixed>  $input
     */
    public function __construct(
        protected Thread $thread,
        protected string $runId,
        protected array $input,
        protected Authenticatable $participant,
        public int $timeout,
        protected ?string $messageId = null,
        protected ?string $conversationId = null,
        protected ?string $userMessageId = null,
    ) {
        $this->onConnection(config('converse.queue.connection'));
        $this->onQueue(config('converse.queue.name'));
    }

    public function handle(BotRegistrar $registrar, WebTurnFactory $factory, TurnRunner $turns): void
    {
        ignore_user_abort(true);
        set_time_limit(0);

        $turn = $this->turn($registrar, $factory);

        $options = $registrar->webConnection($this->bot(), $this->thread->connection())->options();

        $turns->run($turn, $this->runId, $options->expirySeconds(), $options->idleTimeoutSeconds());
    }

    public function failed(?Throwable $exception = null): void
    {
        Container::getInstance()->make(TurnRunner::class)->abandon($this->runId);
    }

    protected function bot(): string
    {
        return (string) $this->thread->bot();
    }

    protected function turn(BotRegistrar $registrar, WebTurnFactory $factory): Turn
    {
        $bot = $registrar->get($this->bot());
        $driver = $registrar->webConnection($this->bot(), $this->thread->connection());
        $chat = AgentUserInteraction::chat($this->input);

        return $factory->make(
            bot: $bot,
            event: $driver->event($bot, $this->thread, $chat, $this->participant, $this->messageId),
            thread: $this->thread,
            input: $chat,
            participant: $this->participant,
            runId: $this->runId,
            conversationId: $this->conversationId,
            userMessageId: $this->userMessageId,
        );
    }
}
