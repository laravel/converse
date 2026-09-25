<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Tool;
use Laravel\Converse\Ai\AgentResolver;
use Laravel\Converse\Ai\Toolset;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Contracts\HandlesActions;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesDirectMessages;
use Laravel\Converse\Contracts\HandlesEvents;
use Laravel\Converse\Contracts\HandlesFallback;
use Laravel\Converse\Contracts\HandlesMentions;
use Laravel\Converse\Contracts\HandlesMessageDeletions;
use Laravel\Converse\Contracts\HandlesMessages;
use Laravel\Converse\Contracts\HandlesMessageUpdates;
use Laravel\Converse\Contracts\HandlesReactions;
use Laravel\Converse\Contracts\HandlesSubscribedMessages;
use Laravel\Converse\Drivers\Terminal\TerminalDriver;
use Laravel\Converse\Drivers\Web\WebDriver;
use Laravel\Converse\Enums\RoutingSlot;
use Laravel\Converse\Exceptions\AgentException;
use Laravel\Converse\Exceptions\InvalidBotException;
use Laravel\Converse\Exceptions\ShouldNotHappenException;
use Laravel\Converse\Scheduling\Schedule;

class Bot
{
    /**
     * @var Collection<int, string>
     */
    protected Collection $connections;

    /** @var array<string, array{class-string, string}> */
    protected array $handlers = [];

    /** @var Collection<string, Schedule> */
    protected Collection $schedules;

    /** @var class-string<Agent>|Closure|null */
    protected Closure|string|null $agent = null;

    /** @var Collection<int, class-string|Closure> */
    protected Collection $registered;

    protected bool $subscribeToMentions = true;

    protected bool $agentFirst = false;

    protected ?int $debounce = null;

    /** @var array<int, class-string<Tool>> */
    protected array $tools = [];

    /** @var array<int, class-string|object> */
    protected array $middleware = [];

    /**
     * @param  class-string|Closure  ...$handlers
     */
    public function __construct(protected string $name, string|Closure ...$handlers)
    {
        $this->connections = collect();
        $this->schedules = collect();
        $this->registered = collect($handlers)->values();

        foreach ($handlers as $handler) {
            if ($handler instanceof Closure || is_subclass_of($handler, Agent::class)) {
                throw new InvalidBotException("Bot [{$name}] may not register an agent. Use [Converse::agent()] to define an agent-driven bot.");
            }

            $this->registerHandler($handler);
        }
    }

    /**
     * @param  class-string<Agent>|Closure  $agent
     */
    public static function agent(string $name, Closure|string $agent): static
    {
        $bot = new static($name);

        $bot->agentFirst = true;
        $bot->registered->push($agent);
        $bot->registerAgent($agent);
        $bot->tools = Toolset::default();

        return $bot;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * @return Collection<int, class-string|Closure>
     */
    public function registered(): Collection
    {
        return $this->registered;
    }

    /**
     * @return class-string<Agent>|Closure|null
     */
    public function agentResolver(): string|Closure|null
    {
        return $this->agent;
    }

    public function channel(string $connection, string $channel): Thread
    {
        $this->registrar()->assertBound($this->name, $connection);

        return new Thread($connection, $channel, bot: $this->name);
    }

    /**
     * @param  string|array<int, string>  $connections
     */
    public function connection(string|array $connections, string ...$additionalConnections): static
    {
        $this->connections = $this->connections
            ->concat(Arr::wrap($connections))
            ->concat($additionalConnections)
            ->unique()
            ->values();

        $this->assertAgentRemembersOnWeb();

        return $this;
    }

    /**
     * @return Collection<int, string>
     */
    public function connectionNames(): Collection
    {
        return $this->connections->isNotEmpty()
            ? $this->connections
            : throw new InvalidBotException("Bot [{$this->name}] has no connection. Call [connection()] when defining the bot.");
    }

    public function debounce(int $seconds): static
    {
        if ($seconds < 0) {
            throw new InvalidBotException("Debounce [{$seconds}] must be a non-negative integer.");
        }

        $this->debounce = $seconds;

        return $this;
    }

    public function debounceSeconds(): int
    {
        return $this->debounce ?? (int) config('converse.processing.debounce');
    }

    /**
     * @return array{class-string, string}|null
     */
    public function handlerFor(RoutingSlot|string $slot): ?array
    {
        return $this->handlers[$slot instanceof RoutingSlot ? $slot->value : $slot] ?? null;
    }

    public function hasConnection(string $name): bool
    {
        return $this->connections()->contains($name);
    }

    /**
     * @return Collection<int, string>
     */
    public function connections(): Collection
    {
        return $this->connections->collect()->push(TerminalDriver::CONNECTION)->unique()->values();
    }

    public function isAgentBot(): bool
    {
        return $this->agentFirst;
    }

    public function listensTo(Message $message, Thread $thread): bool
    {
        return $message->isScheduled()
            || $message->isMention()
            || $message->isDirectMessage()
            || $this->handlerFor(Message::class) !== null
            || $this->handlerFor(RoutingSlot::Event) !== null
            || $this->handlerFor(RoutingSlot::Fallback) !== null
            || $thread->isSubscribed()
            || $thread->startedByBot();
    }

    public function sendDirectMessage(string $connection, User|string $recipient): Thread
    {
        return $this->registrar()->sendDirectMessage($connection, $recipient, $this->name);
    }

    public function schedule(string $prompt, ?string $name = null): Schedule
    {
        $name ??= $this->scheduleName();

        if ($this->schedules->has($name)) {
            throw new InvalidBotException("Bot [{$this->name}] already has a schedule named [{$name}]. Name each schedule when a bot has more than one.");
        }

        return $this->schedules[$name] = new Schedule($this, $name, $prompt);
    }

    protected function scheduleName(): string
    {
        $name = Str::slug($this->name);

        return $name === ''
            ? throw new InvalidBotException("Unable to derive a name for a schedule on bot [{$this->name}]. Pass one explicitly.")
            : $name;
    }

    /**
     * @return Collection<string, Schedule>
     */
    public function schedules(): Collection
    {
        return $this->schedules;
    }

    public function unsubscribeMentions(): static
    {
        $this->subscribeToMentions = false;

        return $this;
    }

    public function subscribesToMentions(): bool
    {
        return $this->subscribeToMentions;
    }

    public function thread(string $connection, string $channel, ?string $thread = null): Thread
    {
        $this->registrar()->assertBound($this->name, $connection);

        return new Thread($connection, $channel, $thread, bot: $this->name);
    }

    public function toolset(): Toolset
    {
        return Toolset::from($this->tools);
    }

    /**
     * @param  class-string|object|array<int, class-string|object>  $middleware
     * @param  class-string|object  ...$additionalMiddleware
     */
    public function middleware(string|object|array $middleware, string|object ...$additionalMiddleware): static
    {
        $this->middleware = array_values([...$this->middleware, ...(is_array($middleware) ? $middleware : [$middleware]), ...$additionalMiddleware]);

        return $this;
    }

    /**
     * @return array<int, class-string|object>
     */
    public function middlewares(): array
    {
        return $this->middleware;
    }

    /**
     * @param  class-string  $handler
     */
    public function withHandler(string $handler): static
    {
        if ($this->registered->contains($handler)) {
            return $this;
        }

        if (is_subclass_of($handler, Agent::class)) {
            throw new InvalidBotException("Bot [{$this->name}] may not register an agent. Use [Converse::agent()] to define an agent-driven bot.");
        }

        if ($this->registered->count() > ($this->agentFirst ? 1 : 0)) {
            throw new InvalidBotException("Bot [{$this->name}] already has a handler.");
        }

        $this->registered->push($handler);

        $this->registerHandler($handler);

        return $this;
    }

    /**
     * @param  iterable<int, class-string<Tool>>|class-string<Tool>  $tools
     */
    public function withoutTools(iterable|string $tools): static
    {
        if (! $this->agentFirst) {
            throw new InvalidBotException("Bot [{$this->name}] has no agent. Use [Converse::agent()] to define an agent-driven bot.");
        }

        $tools = is_string($tools) ? [$tools] : [...$tools];

        foreach ($tools as $tool) {
            if (! is_subclass_of($tool, Tool::class)) {
                throw new InvalidBotException("Bot [{$this->name}] cannot exclude [{$tool}], which is not a Laravel AI tool.");
            }
        }

        $this->tools = array_values(array_diff($this->tools, $tools));

        return $this;
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function resolveAgent(array $parameters = []): Agent
    {
        if ($this->agent === null) {
            throw new ShouldNotHappenException("Bot [{$this->name}] has no agent.");
        }

        $container = Container::getInstance();

        $agent = $this->agent instanceof Closure
            ? $container->call($this->agent, $parameters)
            : $container->make($this->agent);

        if (! $agent instanceof Agent) {
            throw new AgentException("Bot [{$this->name}] did not resolve a Laravel AI agent.");
        }

        return $agent;
    }

    /**
     * @param  class-string<Agent>|Closure  $agent
     */
    protected function registerAgent(string|Closure $agent): void
    {
        $this->agent = $agent;
    }

    /**
     * @param  class-string  $handler
     */
    protected function registerHandler(string $handler): void
    {
        $contracts = [
            HandlesMentions::class => [RoutingSlot::Mention->value, 'handleMention'],
            HandlesDirectMessages::class => [RoutingSlot::DirectMessage->value, 'handleDirectMessage'],
            HandlesSubscribedMessages::class => [RoutingSlot::SubscribedMessage->value, 'handleSubscribedMessage'],
            HandlesFallback::class => [RoutingSlot::Fallback->value, 'handleFallback'],
            HandlesEvents::class => [RoutingSlot::Event->value, 'handle'],
            HandlesMessages::class => [Message::class, 'handleMessage'],
            HandlesMessageUpdates::class => [MessageUpdated::class, 'handleMessageUpdate'],
            HandlesMessageDeletions::class => [MessageDeleted::class, 'handleMessageDeleted'],
            HandlesActions::class => [Action::class, 'handleAction'],
            HandlesReactions::class => [Reaction::class, 'handleReaction'],
            HandlesCommands::class => [Command::class, 'handleCommand'],
        ];

        foreach ($contracts as $contract => [$slot, $method]) {
            if (is_subclass_of($handler, $contract)) {
                if (isset($this->handlers[$slot])) {
                    throw new InvalidBotException("Bot [{$this->name}] has multiple handlers for routing slot [{$slot}].");
                }

                $this->handlers[$slot] = [$handler, $method];
            }
        }
    }

    protected function assertAgentRemembersOnWeb(): void
    {
        if (! is_string($this->agent) || ! $this->connections->contains(fn (string $name): bool => array_key_exists($name, WebDriver::connections()))) {
            return;
        }

        AgentResolver::assertRemembersOnWeb($this->name, $this->agent);
    }

    protected function registrar(): BotRegistrar
    {
        return Container::getInstance()->make(BotRegistrar::class);
    }
}
