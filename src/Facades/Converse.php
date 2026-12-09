<?php

declare(strict_types=1);

namespace Laravel\Converse\Facades;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\LazyCollection;
use Laravel\Ai\Contracts\Agent;
use Laravel\Converse\Accounts\LinkCode;
use Laravel\Converse\AgentBot;
use Laravel\Converse\Ai\Toolset;
use Laravel\Converse\Bot;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Drivers\Web\ChatProps;
use Laravel\Converse\Models\LinkedAccount;
use Laravel\Converse\Testing\ConverseFake;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

/**
 * @method static Bot bot(string $name, class-string|Closure ...$handlers)
 * @method static AgentBot agent(string $name, class-string<Agent>|Closure $agent)
 * @method static void resolveUsersUsing(Closure $callback)
 * @method static void linkAccountView(Closure $view)
 * @method static LinkCode linkCode(Model $account, string $connection)
 * @method static LinkedAccount linkAccount(string $connection, User|string $user, Model $account)
 * @method static bool unlinkAccount(string $connection, User|string $user)
 * @method static Model|null linkedAccount(string $connection, User|string $user)
 * @method static ChatProps chat(string $bot, bool $new = false, ?string $connection = null)
 * @method static ChatProps chatThread(string $bot, string $thread, ?string $connection = null)
 * @method static LazyCollection<int, Thread> chatThreads(string $bot, ?string $connection = null)
 * @method static bool has(string $name)
 * @method static Bot get(string $name)
 * @method static Collection<string, Bot> bots()
 * @method static Toolset tools()
 * @method static Driver connection(string $name, ?string $bot = null)
 * @method static void extend(string $driver, Closure $callback)
 * @method static Thread directMessage(string $connection, User|string $recipient, ?string $bot = null)
 * @method static ConverseFake fake()
 * @method static void incoming(string $bot, BotEvent $event)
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
