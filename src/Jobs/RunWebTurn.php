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
        public string $bot,
        public Thread $thread,
        public string $runId,
        public array $input,
        public Authenticatable $participant,
        public int $timeout,
        public ?string $messageId = null,
        public ?string $conversationId = null,
        public ?string $userMessageId = null,
    ) {
        $this->onConnection(config('converse.queue.connection'));
        $this->onQueue(config('converse.queue.name'));
    }

    public function handle(BotRegistrar $registrar, WebTurnFactory $factory, TurnRunner $turns): void
    {
        ignore_user_abort(true);
        set_time_limit(0);

        try {
            $turn = $this->turn($registrar, $factory);
        } catch (Throwable $throwable) {
            $this->failed($throwable);

            throw $throwable;
        }

        $options = $registrar->webConnection($this->bot, $this->thread->connection())->options();

        $turns->run($turn, $this->runId, $options->expirySeconds(), $options->idleTimeoutSeconds);
    }

    public function failed(?Throwable $exception = null): void
    {
        Container::getInstance()->make(TurnRunner::class)->abandon($this->runId);
    }

    protected function turn(BotRegistrar $registrar, WebTurnFactory $factory): Turn
    {
        $bot = $registrar->registered($this->bot);
        $driver = $registrar->webConnection($this->bot, $this->thread->connection());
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
