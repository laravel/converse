<?php

declare(strict_types=1);

namespace Laravel\Converse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Laravel\Ai\AgentUserInteraction\AgentUserInteraction;
use Laravel\Ai\Contracts\Agent;
use Laravel\Converse\Ai\AgentTurn;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\RunStore;
use Laravel\Converse\Contracts\Turn;
use Laravel\Converse\Drivers\Web\HandlerTurn;
use Laravel\Converse\Drivers\Web\WebDriver;
use Laravel\Converse\Enums\RunStatus;
use Laravel\Converse\Exceptions\ShouldNotHappenException;
use Laravel\Converse\Runs\TurnRunner;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Throwable;

class RunWebTurn implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public int $timeout;

    /**
     * @param  array<string, mixed>  $input
     */
    public function __construct(
        protected string $bot,
        protected Thread $thread,
        protected string $runId,
        protected array $input,
        protected Authenticatable $participant,
        protected ?string $messageId = null,
        protected ?string $conversationId = null,
        protected ?string $userMessageId = null,
    ) {
        $this->onConnection(config('converse.queue.connection'));
        $this->onQueue(config('converse.queue.name'));

        $this->timeout = $this->driver()->runTimeoutSeconds();
    }

    public function handle(TurnRunner $turns, ThreadContext $context): void
    {
        ignore_user_abort(true);
        set_time_limit(0);

        $turns->run($this->turn($context), $this->runId, $this->driver()->timeoutSeconds(), $this->driver()->idleTimeoutSeconds());
    }

    protected function turn(ThreadContext $context): Turn
    {
        $bot = $this->registrar()->registered($this->bot);
        $input = AgentUserInteraction::chat($this->input);

        $event = $this->driver()->event($bot, $this->thread, $input, $this->participant, $this->messageId);

        if ($event instanceof Command || ! $bot->isAgentBot()) {
            return new HandlerTurn($bot, $event, $this->driver(), $this->runId);
        }

        return new AgentTurn(
            $context->for($this->thread, fn (): Agent => $bot->resolveAgent(['thread' => $this->thread])),
            $input,
            $this->thread,
            $this->runId,
            $this->participant,
            $this->conversationId,
            $this->userMessageId,
        );
    }

    public function failed(?Throwable $exception = null): void
    {
        Container::getInstance()->make(RunStore::class)->finish($this->runId, RunStatus::Failed);
    }

    protected function driver(): WebDriver
    {
        $driver = $this->registrar()->connection($this->thread->connection());

        return $driver instanceof WebDriver
            ? $driver
            : throw new ShouldNotHappenException("Connection [{$this->thread->connection()}] is not a web connection.");
    }

    protected function registrar(): BotRegistrar
    {
        return Container::getInstance()->make(BotRegistrar::class);
    }
}
