<?php

declare(strict_types=1);

namespace Laravel\Converse\Facades;

use Closure;
use Illuminate\Support\Facades\Facade;
use Laravel\Ai\Contracts\Agent;
use Laravel\Converse\Ai\Toolset;
use Laravel\Converse\Bot;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Testing\ConverseFake;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

/**
 * @method static Bot bot(string $name, class-string|Closure ...$handlers)
 * @method static Bot agent(string $name, class-string<Agent>|Closure $agent)
 * @method static array<string, mixed> chat(string $bot, bool $new = false, ?string $connection = null)
 * @method static bool has(string $name)
 * @method static Bot registered(string $name)
 * @method static array<string, Bot> bots()
 * @method static Toolset tools()
 * @method static Driver connection(string $name)
 * @method static Driver connectionFor(string $bot, string $name)
 * @method static Driver driverFor(?string $bot, string $connection)
 * @method static void assertBound(string $bot, string $connection)
 * @method static void extend(string $driver, Closure $callback)
 * @method static Thread sendDirectMessage(string $connection, User|string $recipient, ?string $bot = null)
 * @method static ConverseFake fake()
 * @method static void incoming(string $bot, Message|MessageUpdated|MessageDeleted|Action|Reaction|Command $event)
 *
 * @see BotRegistrar
 */
class Converse extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return BotRegistrar::class;
    }
}
