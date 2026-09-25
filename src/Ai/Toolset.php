<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai;

use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Converse\Ai\Tools\CreateCard;
use Laravel\Converse\Ai\Tools\CreateMessage;
use Laravel\Converse\Ai\Tools\CreateReaction;
use Laravel\Converse\Ai\Tools\CreateSubscription;
use Laravel\Converse\Ai\Tools\DeleteMessage;
use Laravel\Converse\Ai\Tools\DeleteReaction;
use Laravel\Converse\Ai\Tools\DeleteSubscription;
use Laravel\Converse\Ai\Tools\GetAttachment;
use Laravel\Converse\Ai\Tools\GetChannel;
use Laravel\Converse\Ai\Tools\GetUser;
use Laravel\Converse\Ai\Tools\ListMessages;
use Laravel\Converse\Ai\Tools\ListUsers;
use Laravel\Converse\Ai\Tools\UpdateCard;
use Laravel\Converse\Ai\Tools\UpdateMessage;
use Laravel\Converse\Ai\Tools\UpdateStatus;
use Laravel\Converse\Contracts\RequiresCapability;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

/**
 * @extends Collection<int, Tool>
 */
class Toolset extends Collection
{
    /** @var array<int, class-string<Tool>> */
    protected const array MESSAGING = [
        CreateMessage::class,
        UpdateMessage::class,
        DeleteMessage::class,
        UpdateStatus::class,
    ];

    /** @var array<int, class-string<Tool>> */
    protected const array CARDS = [
        CreateCard::class,
        UpdateCard::class,
    ];

    /** @var array<int, class-string<Tool>> */
    protected const array REACTION = [
        CreateReaction::class,
        DeleteReaction::class,
    ];

    /** @var array<int, class-string<Tool>> */
    protected const array SUBSCRIPTIONS = [
        CreateSubscription::class,
        DeleteSubscription::class,
    ];

    /** @var array<int, class-string<Tool>> */
    protected const array THREAD_CONTEXT = [
        ListMessages::class,
        ListUsers::class,
        GetUser::class,
        GetChannel::class,
        GetAttachment::class,
    ];

    /**
     * @return array<int, class-string<Tool>>
     */
    public static function default(): array
    {
        return [...static::THREAD_CONTEXT, ...static::REACTION, ...static::SUBSCRIPTIONS];
    }

    public static function everything(): static
    {
        return static::from([...static::THREAD_CONTEXT, ...static::MESSAGING, ...static::CARDS, ...static::REACTION, ...static::SUBSCRIPTIONS]);
    }

    /**
     * @param  array<int, class-string<Tool>>  $tools
     */
    public static function from(array $tools): static
    {
        $thread = Container::getInstance()->make(ThreadContext::class)->thread();

        if (! $thread instanceof Thread) {
            return new static;
        }

        return new static(array_map(static fn (string $tool): Tool => new $tool, $tools))
            ->filter(static fn (Tool $tool): bool => static::usableIn($tool, $thread))
            ->map(static fn (Tool $tool): Tool => $tool instanceof Approvable ? $tool->withoutApproval() : $tool)
            ->values();
    }

    protected static function usableIn(Tool $tool, Thread $thread): bool
    {
        return ! $tool instanceof RequiresCapability || $thread->supports($tool->capability());
    }

    public function cards(): static
    {
        return $this->restrictTo(static::CARDS);
    }

    public function messaging(): static
    {
        return $this->restrictTo(static::MESSAGING);
    }

    public function reaction(): static
    {
        return $this->restrictTo(static::REACTION);
    }

    /**
     * @param  class-string<Tool>  ...$tools
     */
    public function requireApproval(string ...$tools): static
    {
        return $this->map(fn (Tool $tool): Tool => $tool instanceof Approvable && ($tools === [] || in_array($tool::class, $tools, true))
            ? (clone $tool)->requireApproval()
            : $tool);
    }

    public function subscriptions(): static
    {
        return $this->restrictTo(static::SUBSCRIPTIONS);
    }

    public function threadContext(): static
    {
        return $this->restrictTo(static::THREAD_CONTEXT);
    }

    /**
     * @param  class-string<Tool>  ...$tools
     */
    public function without(string ...$tools): static
    {
        return $this->reject(fn (Tool $tool): bool => in_array($tool::class, $tools, true))->values();
    }

    /**
     * @param  array<int, class-string<Tool>>  $tools
     */
    protected function restrictTo(array $tools): static
    {
        return $this->filter(fn (Tool $tool): bool => in_array($tool::class, $tools, true))->values();
    }
}
