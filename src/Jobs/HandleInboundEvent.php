<?php

declare(strict_types=1);

namespace Laravel\Converse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Laravel\Converse\Actions\CreateInboundAttachmentsAction;
use Laravel\Converse\Bot;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Concurrency\ConcurrencyManager;

class HandleInboundEvent implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $timeout;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(protected string $bot, protected string $chatConnection, protected array $payload)
    {
        $this->onConnection(config('converse.queue.connection'));
        $this->onQueue(config('converse.queue.name'));

        $this->timeout = (int) config('converse.processing.timeout');
    }

    public function bot(): string
    {
        return $this->bot;
    }

    public function chatConnection(): string
    {
        return $this->chatConnection;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->payload;
    }

    public function handle(BotRegistrar $registrar, ConcurrencyManager $concurrency, CreateInboundAttachmentsAction $action): void
    {
        $bot = $registrar->registered($this->bot);

        $driver = $registrar->driverFor($this->bot, $this->chatConnection);

        $deadline = microtime(true) + max(1.0, $this->timeout / 2);

        foreach ($driver->events($this->payload) as $event) {
            if (! $concurrency->handles($bot, $event)) {
                continue;
            }

            $message = $this->staging($concurrency, $bot, $event);

            if ($message instanceof Message) {
                $staged = $action->handle($driver, $message, $deadline);

                $event = $event instanceof MessageUpdated ? $event->withMessage($staged) : $staged;
            }

            $concurrency->dispatch($bot, $event);
        }
    }

    protected function staging(ConcurrencyManager $concurrency, Bot $bot, Message|MessageUpdated|MessageDeleted|Action|Reaction|Command $event): ?Message
    {
        if ($event instanceof Message) {
            return $event;
        }

        if (! $event instanceof MessageUpdated || $event->message()->user()->isSelf()) {
            return null;
        }

        return $concurrency->handles($bot, $event->message()) || $bot->handlerFor(MessageUpdated::class) !== null
            ? $event->message()
            : null;
    }
}
