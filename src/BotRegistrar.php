<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Agent;
use Laravel\Converse\Ai\Toolset;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Concurrency\ConcurrencyManager;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Contracts\Drivers\SupportsCreateDirectMessages;
use Laravel\Converse\Drivers\Web\WebChat;
use Laravel\Converse\Drivers\Web\WebDriver;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Exceptions\BotNotRegisteredException;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Exceptions\UnsupportedCapabilityException;
use Laravel\Converse\Testing\ConverseFake;

class BotRegistrar
{
    /**
     * @var Collection<string, Bot>
     */
    protected Collection $bots;

    protected ?ConverseFake $fake = null;

    public function __construct(protected ConverseManager $manager)
    {
        $this->bots = collect();
    }

    /**
     * @param  class-string|Closure  ...$handlers
     */
    public function bot(string $name, string|Closure ...$handlers): Bot
    {
        $bot = $this->bots->get($name);

        if (! $bot instanceof Bot) {
            return $this->bots[$name] = new Bot($name, ...$handlers);
        }

        if ($handlers !== [] && array_values($handlers) !== $bot->registered()->all()) {
            throw new InvalidBotException("Bot [{$name}] has already been registered with a different handler.");
        }

        return $bot;
    }

    /**
     * @param  class-string<Agent>|Closure  $agent
     */
    public function agent(string $name, string|Closure $agent): Bot
    {
        $bot = $this->bots->get($name);

        if (! $bot instanceof Bot) {
            return $this->bots[$name] = Bot::agent($name, $agent);
        }

        if ($agent !== $bot->registered()->first()) {
            throw new InvalidBotException("Bot [{$name}] has already been registered with a different handler.");
        }

        return $bot;
    }

    /**
     * @return array<string, mixed>
     */
    public function chat(string $bot, bool $new = false, ?string $connection = null): array
    {
        return Container::getInstance()->make(WebChat::class)->payload($this->registered($bot), $new, $connection);
    }

    public function has(string $name): bool
    {
        return $this->bots->has($name);
    }

    public function registered(string $name): Bot
    {
        return $this->bots[$name] ?? throw new BotNotRegisteredException("Bot [{$name}] is not registered.");
    }

    /**
     * @return Collection<string, Bot>
     */
    public function bots(): Collection
    {
        return $this->bots;
    }

    public function tools(): Toolset
    {
        return Toolset::everything();
    }

    public function connection(string $name): Driver
    {
        return $this->fake ?? $this->manager->instance($name);
    }

    public function connectionFor(string $bot, string $name): Driver
    {
        $this->assertBound($bot, $name);

        return $this->connection($name);
    }

    public function webConnection(string $bot, ?string $connection = null): WebDriver
    {
        $name = $connection ?? $this->registered($bot)->connectionNames()->first(
            fn (string $name): bool => array_key_exists($name, WebDriver::connections()),
        );

        if ($name === null) {
            throw new InvalidBotException("Bot [{$bot}] has no web connection.");
        }

        $this->assertBound($bot, $name);

        $driver = $this->manager->instance($name);

        if (! $driver instanceof WebDriver) {
            throw new InvalidBotException("Bot [{$bot}] has no web connection named [{$name}].");
        }

        return $driver;
    }

    public function assertBound(string $bot, string $connection): void
    {
        if (! $this->registered($bot)->hasConnection($connection)) {
            throw new InvalidBotException("Bot [{$bot}] is not bound to the [{$connection}] connection.");
        }
    }

    public function driverFor(?string $bot, string $connection): Driver
    {
        return $bot === null
            ? $this->connection($connection)
            : $this->connectionFor($bot, $connection);
    }

    public function extend(string $driver, Closure $callback): void
    {
        $this->manager->extend($driver, $callback);
    }

    public function fake(): ConverseFake
    {
        return $this->fake ??= new ConverseFake;
    }

    public function sendDirectMessage(string $connection, User|string $recipient, ?string $bot = null): Thread
    {
        $driver = $this->driverFor($bot, $connection);

        if (! $driver instanceof SupportsCreateDirectMessages) {
            throw new UnsupportedCapabilityException(sprintf(
                'The [%s] connection does not support %s.',
                $connection,
                Capability::CreateDirectMessage->label(),
            ));
        }

        $user = $recipient instanceof User ? $recipient : new User($recipient);
        $resolved = $driver->createDirectMessage($user->id());
        $thread = new Thread($connection, $resolved->channel()->id(), $resolved->id(), $user, directMessage: true, bot: $bot);

        if ($driver instanceof ConverseFake) {
            $driver->recordDirectMessage($thread, $user->id());
        }

        return $thread;
    }

    public function incoming(string $bot, Message|MessageUpdated|MessageDeleted|Action|Reaction|Command $event): void
    {
        $this->assertBound($bot, $event->thread()->connection());

        Container::getInstance()->make(ConcurrencyManager::class)->dispatch($this->registered($bot), $event);
    }
}
