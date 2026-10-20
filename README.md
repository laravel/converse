# Laravel Converse

- [Introduction](#introduction)
- [Installation](#installation)
    - [Web Chat](#web-chat)
- [Configuration](#configuration)
    - [Slack](#slack)
    - [Telegram](#telegram)
    - [GitHub](#github)
    - [Web](#web)
    - [Webhooks](#webhooks)
    - [Pruning](#pruning)
- [Defining Bots](#defining-bots)
    - [Creating Handlers](#creating-handlers)
    - [Handler Contracts](#handler-contracts)
    - [Subscriptions](#subscriptions)
    - [Batching and Debouncing](#batching-and-debouncing)
    - [Middleware](#middleware)
- [Talking From the Terminal](#talking-from-the-terminal)
- [Bot Events](#bot-events)
- [Threads](#threads)
    - [Sending Messages](#sending-messages)
    - [Editing, Deleting, and Reacting](#editing-deleting-and-reacting)
    - [Typing Indicators](#typing-indicators)
    - [Thread Meta](#thread-meta)
    - [Message History](#message-history)
    - [Channels and Direct Messages](#channels-and-direct-messages)
    - [Capabilities](#capabilities)
    - [Platform Clients](#platform-clients)
- [Cards](#cards)
    - [Buttons](#buttons)
    - [Raw Platform Payloads](#raw-platform-payloads)
- [Attachments](#attachments)
- [AI Agents](#ai-agents)
    - [Agent-Driven Bots](#agent-driven-bots)
    - [Overriding Agent Behavior](#overriding-agent-behavior)
    - [Agent Tools](#agent-tools)
    - [Tool Approvals](#tool-approvals)
    - [Scheduled Turns](#scheduled-turns)
- [Custom Drivers](#custom-drivers)
- [Testing](#testing)

## Introduction

Laravel Converse provides one API for building chat bots on Slack, Telegram, GitHub, and the web. Converse turns each platform's webhooks into bot events, routes them to your handler classes, and gives you a `Thread` object for replying, reacting, and editing on any platform.

Converse also integrates with [Laravel AI](https://github.com/laravel/ai). You may drive a bot with an AI agent in one line, and Converse handles conversation memory, typing indicators, thread-aware tools, and tool approvals.

## Installation

Converse requires PHP 8.4+ and Laravel 13+. To get started, install Converse via the Composer package manager:

```shell
composer require laravel/converse
```

Next, run the `converse:install` Artisan command. It publishes the configuration file, the `routes/bot.php` file where you register your bots, and the Converse and Laravel AI migrations. It also creates an `assistant` agent in `app/Ai/Agents`, registers it in `routes/bot.php`, and offers to run your migrations:

```shell
php artisan converse:install
```

### Web Chat

The `converse:install` command asks whether you plan to build a web chat. When you answer yes on an application using Inertia with Vue or React, it also scaffolds a chat for the browser. It registers the `assistant` agent on the `web` connection, publishes a chat page, adds the `/chat` routes, and installs and builds `@laravel/converse-vue` or `@laravel/converse-react` with the package manager your lock file names.

The scaffolded `assistant` is an [agent-driven bot](#agent-driven-bots), so set your AI provider key before chatting with it. Web turns run on your queue by default, so keep a queue worker running, as described under [Web](#web).

The page continues the user's latest conversation, and its "New conversation" button posts to `/chat/new`, which flashes `new_conversation` to the session and redirects back to `/chat`. Since the flag lives in the session for a single request, there is no URL to clean up and a reload can never start another conversation:

```php
Route::get('chat', function (Request $request) {
    return Inertia::render('Chat', [
        'chat' => Converse::chat('assistant', new: $request->session()->has('new_conversation')),
    ]);
})->middleware(['auth', 'verified'])->name('chat');

Route::post('chat/new', function () {
    return to_route('chat')->with('new_conversation', true);
})->middleware(['auth', 'verified'])->name('chat.new');
```

`Converse::chat` returns the props a chat mounts on. With Inertia 3 installed, the transcript is paged: the page receives the newest 50 messages as an Inertia scroll prop, and the scaffolded page wraps them in Inertia's `<InfiniteScroll>`, which loads older pages as the user scrolls up. You may change the page size using the `perPage` method:

```php
'chat' => Converse::chat('assistant')->perPage(20),
```

The scaffolded page starts a new conversation with Inertia's `<Form>` and the `reset: ['chat.messages']` visit option, since `<InfiniteScroll>` keeps its cursors across visits to the same page and a new conversation must not load the previous thread's older pages.

Without Inertia, the props are `Arrayable` and `JsonSerializable`, so a Blade view or JSON response receives a plain array holding the newest page, oldest message first.

An agent bound to a web connection must use Laravel AI's `RemembersConversations` trait, since the browser transcript is read back from the agent's stored conversation. Converse throws an `InvalidBotException` on the first web turn when the agent does not remember its conversations.

A handler bot on a web connection sees the [resolved user](#resolving-users) as `$message->user()`, built from its auth identifier, or its key when it is not authenticatable, and its `name` attribute. You may hand your handlers something else by adding a `toConverseUser` method to your user model:

```php
use Laravel\Converse\User as ConverseUser;

public function toConverseUser(): ConverseUser
{
    return new ConverseUser(id: (string) $this->getKey(), name: $this->name, username: $this->email);
}
```

To build each user their own agent, such as one whose tools depend on the user's role, resolve the agent with a closure that accepts `$participant`. On a web connection, the closure receives the user the chat belongs to, by default the signed in user who sent the turn. You may pass that user to the agent and its tools. Converse passes the user by name, so the parameter must be named `$participant`:

```php
use App\Ai\Agents\Assistant;
use App\Models\User;

Converse::agent('assistant', fn (User $participant) => new Assistant($participant))
    ->connection('web');
```

Converse does not sign anyone in while a turn runs, so `auth()->user()` returns `null` on a queue worker. Pass the user to the agent and its tools instead. The `$participant` argument is `null` when a turn has no user, such as a guest's turn or one on Slack and Telegram. Type it `?User` unless every turn the bot answers has a user.

## Configuration

Each chat platform is a "connection" in the `connections` array of your `config/converse.php` file. A connection names a driver and its credentials, so one platform may appear several times with different tokens:

```php
'connections' => [
    'slack' => [
        'driver' => 'slack',
        'bot_token' => env('SLACK_BOT_TOKEN'),
        'webhook_secret' => env('SLACK_WEBHOOK_SECRET'),
    ],

    'telegram' => [
        'driver' => 'telegram',
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
    ],

    'github' => [
        'driver' => 'github',
        'app_id' => env('GITHUB_APP_ID'),
        'private_key' => env('GITHUB_PRIVATE_KEY'),
        'webhook_secret' => env('GITHUB_WEBHOOK_SECRET'),
        'base_url' => env('GITHUB_API_URL', 'https://api.github.com'),
    ],
],
```

### Slack

To create a Slack application, open [api.slack.com/apps](https://api.slack.com/apps), click **Create New App**, choose **From a manifest**, and paste the manifest below. Replace `support` with your bot's name and each URL with your [webhook URL](#webhooks):

```yaml
display_information:
  name: support
features:
  bot_user:
    display_name: support
    always_online: true
  agent_view:
    agent_description: Answers questions from the support team.
  slash_commands:
    - command: /support
      url: https://your-app.laravel.cloud/converse/support/slack
      description: Talk to the support bot
      should_escape: false
oauth_config:
  scopes:
    bot:
      - app_mentions:read
      - assistant:write
      - channels:history
      - channels:read
      - chat:write
      - chat:write.public
      - commands
      - files:read
      - files:write
      - groups:history
      - groups:read
      - im:history
      - im:read
      - im:write
      - mpim:history
      - mpim:read
      - reactions:read
      - reactions:write
      - users:read
settings:
  event_subscriptions:
    request_url: https://your-app.laravel.cloud/converse/support/slack
    bot_events:
      - app_mention
      - message.channels
      - message.groups
      - message.im
      - message.mpim
      - reaction_added
      - reaction_removed
  interactivity:
    is_enabled: true
    request_url: https://your-app.laravel.cloud/converse/support/slack
```

> [!NOTE]
> Slack verifies the URL as soon as you create the application, so deploy your application first.

Next, install the application into your workspace. Copy the "Bot User OAuth Token" from **Install App** and the "Signing Secret" from **Basic Information** into your environment file:

```ini
SLACK_BOT_TOKEN=xoxb-your-bot-token
SLACK_WEBHOOK_SECRET=your-signing-secret
```

Finally, invite the bot to each channel with `/invite @support`. Direct messages need no invitation. You should reinstall the application whenever its scopes change.

### Telegram

To create a Telegram bot, send `/newbot` to [@BotFather](https://t.me/botfather). Place the token and the username, without the `@`, in your environment file:

```ini
TELEGRAM_BOT_TOKEN=123456789:your-bot-token
TELEGRAM_BOT_USERNAME=support_bot
```

You may generate a webhook secret using the `converse:webhook-secret` Artisan command, which writes it to your environment file:

```shell
php artisan converse:webhook-secret telegram
```

Then, register your [webhook URL](#webhooks) and secret with Telegram:

```shell
curl -X POST "https://api.telegram.org/bot${TELEGRAM_BOT_TOKEN}/setWebhook" \
    -d "url=${APP_URL}/converse/support/telegram" \
    -d "secret_token=${TELEGRAM_WEBHOOK_SECRET}" \
    -d "allowed_updates=[\"message\",\"edited_message\",\"channel_post\",\"edited_channel_post\",\"callback_query\",\"message_reaction\"]"
```

By default, a Telegram bot only sees group messages that mention it. To receive every group message, send `/setprivacy` to BotFather and choose "Disable".

### GitHub

On GitHub, the repository is the channel, each issue or pull request is a thread, and every comment is a message. The body of an issue or pull request is the first message in its thread. Comments on a pull request's "Files changed" tab form their own threads, so a reply your bot posts there lands under the review comment it answers:

| Conversation | Channel | Thread |
| --- | --- | --- |
| Issue or pull request conversation | `laravel/converse` | `42` |
| Pull request review comment | `laravel/converse` | `42:review:{root comment ID}` |

Your bot comments as a GitHub App, which has its own `{slug}[bot]` identity, receives higher rate limits than a user, and may be installed on many accounts. GitHub signs every webhook with a secret you choose. You may generate one using the `converse:webhook-secret` Artisan command, which writes it to your environment file:

```shell
php artisan converse:webhook-secret github
```

GitHub sends the secret in the `X-Hub-Signature-256` header of every delivery, and Converse rejects any request whose signature does not match.

#### Creating a GitHub App

To create the app, open **Settings > Developer settings > GitHub Apps** for your user or organization and click **New GitHub App**. Configure the app as follows:

- **Webhook URL**: your [webhook URL](#webhooks), such as `https://your-app.laravel.cloud/converse/support/github`.
- **Webhook secret**: the value of `GITHUB_WEBHOOK_SECRET`.
- **Repository permissions**: set **Issues** and **Pull requests** to "Read and write". **Metadata** is "Read-only" by default.
- **Subscribe to events**: check **Issues**, **Issue comment**, **Pull request**, and **Pull request review comment**.
- **Where can this GitHub App be installed?**: choose "Any account" to install the app on accounts other than your own.

After creating the app, note its "App ID", click **Generate a private key**, and install the app on the repositories your bot serves. Then, place the App ID and the private key in your environment file. Wrap the key in double quotes so it may span several lines, or point to the key file instead:

```ini
GITHUB_APP_ID=123456
GITHUB_PRIVATE_KEY="-----BEGIN RSA PRIVATE KEY-----
MIIEpAIBAAKCAQEA...
-----END RSA PRIVATE KEY-----"

# Or...
GITHUB_PRIVATE_KEY=file:///path/to/your-app.private-key.pem
```

Converse signs a short-lived token with your private key, exchanges it for an installation access token, and caches that token until shortly before it expires. Converse reads the installation ID from each webhook delivery and looks it up for repositories it has not heard from, so one app may serve every account it is installed on. Calls that name no repository, such as looking up a user, use the installation that last delivered a webhook, or the app's first installation until one does. Converse drops a cached installation or token GitHub rejects and looks it up again, so reinstalling the app needs no intervention.

Converse resolves the app's `{slug}[bot]` login automatically and treats both `@{slug}` and `@{slug}[bot]` as mentions of your bot.

#### GitHub Platform Differences

GitHub renders comments as GitHub Flavored Markdown. A plain string is posted as literal text, so Markdown punctuation is escaped and `@` handles do not notify anyone; send `Markdown` for formatting and [mentions](#sending-messages). A [card](#cards) is rendered as Markdown: link buttons become links and every other control becomes a bold label. You may post your own Markdown in place of a card using a [raw payload](#raw-platform-payloads) with a `body` key.

Because GitHub has no buttons, [tool approval](#tool-approvals) cards ask the requester to reply with `approve` or `reject`. The reply may mention the bot, such as `@support approve`.

Your bot may add and remove the eight reactions GitHub offers:

| `Emoji` | GitHub reaction |
| --- | --- |
| `ThumbsUp` | `+1` |
| `ThumbsDown` | `-1` |
| `Laugh` | `laugh` |
| `Thinking` | `confused` |
| `Heart` | `heart` |
| `Party` | `hooray` |
| `Rocket` | `rocket` |
| `Eyes` | `eyes` |

GitHub has no typing indicators, attachments, ephemeral messages, or direct messages, it does not deliver reaction events, and the body of an issue or pull request may be edited but not deleted. You may check any feature ahead of time using the [capabilities](#capabilities) API.

If your repositories live on GitHub Enterprise Server, point the `GITHUB_API_URL` environment variable at your instance's API root:

```ini
GITHUB_API_URL=https://github.example.com/api/v3
```

### Web

A `web` connection serves a chat in your own pages instead of a chat platform. The published configuration file already contains one:

```php
'web' => [
    'driver' => 'web',
    'middleware' => ['web'],
    'guard' => env('CONVERSE_WEB_GUARD'),
    'guests' => env('CONVERSE_WEB_GUESTS', false),
    'queue' => env('CONVERSE_WEB_QUEUE', true),
    'run_timeout' => env('CONVERSE_WEB_RUN_TIMEOUT', 60),
    'idle_timeout' => env('CONVERSE_WEB_IDLE_TIMEOUT', 30),
    'transport' => env('CONVERSE_WEB_TRANSPORT', 'stream'),
    'stream_interval' => env('CONVERSE_WEB_STREAM_INTERVAL', 0.1),
    'stream_heartbeat' => env('CONVERSE_WEB_STREAM_HEARTBEAT', 2),
    'poll_interval' => env('CONVERSE_WEB_POLL_INTERVAL', 2),
],
```

Each bot bound to the connection receives routes under `/converse/{bot}/{connection}`, wrapped in the `middleware` you list. Converse refuses any request without a [resolved user](#resolving-users) unless the connection allows guests, so the connection needs only the `web` middleware, which starts the session. Your bot [middleware](#middleware) runs for web turns too, so a middleware that drops the event keeps it from reaching the bot.

#### Resolving Users

By default, a web chat belongs to the signed in user, who is stored as the participant of the agent's conversation. Converse reads that user from your default guard. To use another guard, such as the one for an admin panel, set the connection's `guard` option:

```php
'guard' => 'admin',
```

The page that renders `Converse::chat` and the chat's requests then read the user from that guard. Put the page behind the same guard, such as with the `auth:admin` middleware.

You may resolve a different model, such as a team member, using the `resolveUsersUsing` method, which receives the request and the name of the web connection, typically in the `boot` method of your application's `AppServiceProvider`:

```php
use App\Models\TeamMember;
use Illuminate\Http\Request;
use Laravel\Converse\Facades\Converse;

Converse::resolveUsersUsing(function (Request $request, string $connection): ?TeamMember {
    return $request->user()?->currentTeamMember;
});
```

The resolver decides whose chat a request sees, so return only a user the request may chat as. A custom resolver replaces the `guard` option, so read the guard you need explicitly, such as `$request->user('admin')`.

When no user is resolved, Converse refuses the chat: `Converse::chat` throws an `AuthenticationException`, and the chat's requests are answered with a `401` response. To let guests chat without signing in, set the connection's `guests` option to `true`. Rate limit its routes too, since a guest chat runs your agent for anyone who visits:

```php
'middleware' => ['web', 'throttle:30,1'],
'guests' => true,
```

Guests are refused by any `auth` middleware before Converse sees them, so remove `auth` and `verified` from the connection's `middleware` and from the route of the page that renders `Converse::chat`.

A guest's chat belongs to their session, and the agent's conversation belongs to the thread, just as it does on Slack and Telegram. Handlers then see an anonymous `$message->user()`.

To allow guests per bot, call the `allowGuests` method. It takes precedence over the `guests` option of every web connection the bot is bound to:

```php
Converse::agent('sales', SalesAgent::class)
    ->connection('web')
    ->allowGuests();
```

You may pass `false` to refuse guests on a connection that allows them:

```php
Converse::agent('billing', BillingAgent::class)
    ->connection('web')
    ->allowGuests(false);
```

By default, Converse dispatches each turn to its [queue](#webhooks), so a queue worker must be running, such as `php artisan queue:work`. The queue connection's `retry_after` must exceed the `run_timeout`, or a slow turn would be picked up twice. Converse throws when it does not.

When the `queue` option is `false`, or the queue connection uses the `sync` driver, the turn runs after the response is sent instead and needs no worker. Running a turn after the response requires PHP-FPM, as in Herd or Forge, since `php artisan serve` cannot finish a response early.

A thread answers one turn at a time, and a turn may run for `run_timeout` seconds. While it is live, the stream checks for new events every `stream_interval` seconds and pings every `stream_heartbeat` seconds, so a closed tab frees its worker quickly. You may set `stream_heartbeat` to `0` to stop pinging. A stream that sees no new event for `idle_timeout` seconds lets go, and the browser reconnects from where it left off. A stream with nothing live ends at once, so an idle tab holds no connection open.

A stream holds a PHP worker for as long as its run is live, so each open chat with a live run needs a free worker. To answer chats without holding a worker, set the `transport` option to `poll`:

```ini
CONVERSE_WEB_TRANSPORT=poll
```

The browser then reads the thread's new events every `poll_interval` seconds, and each request returns as soon as it has caught up. Answers arrive in batches rather than token by token. The `stream_interval` and `stream_heartbeat` options apply only to `stream`.

To choose the transport per bot, call the `poll` or `stream` method. Both accept an interval in seconds, which replaces the connection's `poll_interval` or `stream_interval`:

```php
Converse::agent('support', SupportAgent::class)
    ->connection('web')
    ->poll(5);
```

### Webhooks

Converse registers one webhook route for every bot and connection:

```text
{APP_URL}/converse/{bot}/{connection}
```

Converse verifies and acknowledges each webhook at once, then handles it in a queued `HandleInboundEvent` job. You may choose the queue connection and name with the `queue` options in your configuration file.

### Pruning

Converse keeps threads and the event log of web runs for the number of days in the `storage.retention` option (`CONVERSE_STORAGE_RETENTION`, 60 by default). The `ThreadEvent` and `Thread` models are prunable: events are pruned once their run ended before the retention period, and threads once they have been idle that long and have no subscription, along with their transcript and staged attachments. Since the `model:prune` command only discovers the models in your `app/Models` directory, name Converse's models when you schedule it in your application's `routes/console.php` file:

```php
use Illuminate\Support\Facades\Schedule;
use Laravel\Converse\Models\Thread;
use Laravel\Converse\Models\ThreadEvent;

Schedule::command('model:prune', [
    '--model' => [ThreadEvent::class, Thread::class],
])->daily();
```

## Defining Bots

You may register bots in your `routes/bot.php` file using the `Converse` facade. A bot has a name, a handler class, and the connections it listens on:

```php
use App\Bots\SupportBot;
use Laravel\Converse\Facades\Converse;

Converse::bot('support', SupportBot::class)
    ->connection('slack', 'telegram');
```

To list every registered bot, run the `converse:list` Artisan command.

### Creating Handlers

To create a handler, run the `make:bot` Artisan command:

```shell
php artisan make:bot SupportBot
```

The command places the handler in `app/Bots`. The container resolves handlers, so you may type-hint dependencies in the constructor:

```php
namespace App\Bots;

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\HandlesMentions;

class SupportBot implements HandlesMentions
{
    public function handleMention(Message $message): void
    {
        $message->thread()->send('Hello, '.($message->user()->name() ?? 'there').'!');
    }
}
```

### Handler Contracts

A handler receives an event type by implementing its contract from the `Laravel\Converse\Contracts` namespace:

| Contract | Method | Receives |
| --- | --- | --- |
| `HandlesDirectMessages` | `handleDirectMessage` | Messages sent directly to the bot |
| `HandlesSubscribedMessages` | `handleSubscribedMessage` | Messages in [subscribed threads](#subscriptions) |
| `HandlesMentions` | `handleMention` | Messages that mention the bot |
| `HandlesMessages` | `handleMessage` | Any other message |
| `HandlesMessageUpdates` | `handleMessageUpdate` | Edited messages |
| `HandlesMessageDeletions` | `handleMessageDeletion` | Deleted messages |
| `HandlesCommands` | `handleCommand` | Slash commands |
| `HandlesActions` | `handleAction` | Button clicks and selections |
| `HandlesReactions` | `handleReaction` | Emoji reactions |
| `HandlesFallback` | `handleFallback` | Any event without another handler |

A message goes to the first matching method, in the order of the table. Converse ignores messages the bot sent itself.

### Subscriptions

The `subscribe` method sends every later message in a thread to `handleSubscribedMessage`. This is useful when a bot should follow a conversation after one mention:

```php
public function handleMention(Message $message): void
{
    $message->thread()->subscribe();
}
```

You may stop with the `unsubscribe` method and check the state with `isSubscribed`.

### Batching and Debouncing

Converse runs one turn per thread at a time. Messages that arrive during a turn join the next turn, and the `batch` method returns every message the turn covers:

```php
foreach ($message->batch() as $turn) {
    // ...
}
```

To wait for rapid messages before a turn starts, pass a number of seconds to the `debounce` method:

```php
Converse::bot('support', SupportBot::class)
    ->connection('slack')
    ->debounce(3);
```

### Middleware

Middleware may inspect, rewrite, or drop an event before any handler runs. To create middleware, run the `make:bot-middleware` Artisan command:

```shell
php artisan make:bot-middleware OnlyAllowedUsers
```

Call `$next` to pass the event on, or return without calling it to drop the event:

```php
use Closure;
use Laravel\Converse\Contracts\BotEvent;

class OnlyAllowedUsers
{
    public function handle(BotEvent $event, Closure $next): mixed
    {
        if (! in_array($event->user()->id(), ['U123', 'U456'])) {
            return null;
        }

        return $next($event);
    }
}
```

Then, register the middleware with the `middleware` method, which accepts class names, closures, or instances:

```php
Converse::bot('support', SupportBot::class)
    ->connection('slack')
    ->middleware(OnlyAllowedUsers::class);
```

## Talking From the Terminal

You may talk to any bot from your terminal, without a platform or a deployment, using the `converse:chat` Artisan command:

```shell
php artisan converse:chat support
```

Your input reaches the bot as a direct message, and a line that starts with `/` arrives as a command. Type `exit` to leave. The command is also available as `agent:chat`.

## Bot Events

Every event provides a `thread` method that returns its [`Thread`](#threads). The events live in the `Laravel\Converse\BotEvents` namespace:

| Event | Key methods |
| --- | --- |
| `Message` | `text`, `user`, `sentAt`, `isMention`, `isDirectMessage`, `attachments`, `isEdited`, `batch` |
| `Command` | `command`, `text`, `user` |
| `Action` | `actionId`, `value`, `messageId`, `user` |
| `Reaction` | `emoji`, `is`, `isAdded`, `messageId`, `user` |
| `MessageUpdated` | `message` |
| `MessageDeleted` | `messageId`, `deletedAt` |

For example, a command handler may match on the command name, which arrives without its slash:

```php
use Laravel\Converse\BotEvents\Command;

public function handleCommand(Command $command): void
{
    match ($command->command()) {
        'ping' => $command->thread()->send('pong'),
        default => $command->thread()->send("Unknown command [/{$command->command()}]."),
    };
}
```

The `is` method on a `Reaction` compares emoji across platform formats:

```php
use Laravel\Converse\Enums\Emoji;

if ($reaction->is(Emoji::ThumbsUp) && $reaction->isAdded()) {
    // ...
}
```

## Threads

The `Laravel\Converse\Thread` object represents a conversation. You may also build one for outbound work:

```php
$thread = Converse::bot('support')->thread('slack', 'C0123456789');
```

### Sending Messages

The `send` method accepts text, `Markdown`, or a [card](#cards), and returns a `SentMessage`:

```php
use Laravel\Converse\Markdown;

$thread->send('Deployment complete.');

$thread->send(Markdown::make('**Deployed** - see the [notes](https://example.com).'));
```

The `sendEphemeral` method sends a message only the triggering user can see. On platforms without ephemeral messages, Converse sends a direct message instead. On platforms with neither, such as GitHub, it throws an `UnsupportedCapabilityException`.

To mention a user, embed the `mention` method's result in a `Markdown` message:

```php
$thread->send(Markdown::make('Reviewed by '.$thread->mention($message->user())));
```

### Editing, Deleting, and Reacting

The `SentMessage` returned by `send` may be edited, deleted, or reacted to:

```php
use Laravel\Converse\Enums\Emoji;

$sent = $thread->send('Working on it...');

$sent->edit('All done!');
$sent->addReaction(Emoji::Rocket);
$sent->removeReaction(Emoji::Rocket);
$sent->delete();
```

> [!NOTE]
> Telegram allows one bot reaction per message, so a new reaction replaces the previous one.

### Typing Indicators

The `updateStatus` method shows the platform's typing indicator, and `clearStatus` hides it. Slack and the terminal also display an optional status text:

```php
$thread->updateStatus('Searching the docs...');

$thread->clearStatus();
```

### Thread Meta

Each thread has a durable meta store, so your bot may remember state between turns:

```php
$thread->putMeta('step', 'awaiting-order-number');

$step = $thread->meta('step');

$thread->forgetMeta('step');
```

### Message History

The `messages` method returns the thread's transcript. Converse reads the platform's history when the driver supports it, and falls back to the messages it stored:

```php
foreach ($thread->messages(limit: 20) as $message) {
    // ...
}
```

The `users` method returns the human participants, and `attachments` returns every stored attachment.

### Channels and Direct Messages

The `forChannel` method returns the parent channel of a thread, so you may post outside the thread:

```php
$thread->forChannel()->send('Posted in the channel.');
```

The `channel` method returns a `Channel` with its `id`, `name`, `memberCount`, and `isDirectMessage`. Converse reads unknown values from the platform on first use, and returns `null` for values the platform does not provide.

To message a user directly, call the `directMessage` method on the bot:

```php
Converse::bot('support')
    ->directMessage('slack', $userId)
    ->send('Your export is ready.');
```

### Capabilities

An unsupported feature throws an `UnsupportedCapabilityException`. You may check support first with the `supports` method and the `Capability` enum:

```php
use Laravel\Converse\Enums\Capability;

if ($thread->supports(Capability::EditMessage)) {
    $sent->edit('Updated.');
}
```

### Platform Clients

When Converse does not wrap a platform feature, such as opening a Slack modal, you may call the platform's API directly. The `client` method returns an `Illuminate\Http\Client\PendingRequest` with the connection's credentials, base URL, and timeout already applied:

```php
$thread->client()->post('views.open', [
    'trigger_id' => $triggerId,
    'view' => $view,
]);
```

You may also create a client without a thread through the `Converse` facade. GitHub installation tokens are issued per repository, so pass the repository as the second argument; without it, Converse uses the app's first installation:

```php
use Laravel\Converse\Facades\Converse;

Converse::client('slack')->post('conversations.join', ['channel' => 'C123']);
Converse::client('github', 'laravel/converse')->get('repos/laravel/converse/labels');
```

Slack and GitHub requests are made against `https://slack.com/api` and the GitHub API, and a Slack response with `ok: false` throws a `DriverException`. Telegram requests are made against the bot endpoint, so you may pass only the method name. Because the client is a standard Laravel HTTP client, `Http::fake()` and `Http::assertSent()` work as usual. Connections without a platform API, such as `web` and `terminal`, throw an `UnsupportedCapabilityException`.

## Cards

Cards are structured messages that each driver renders natively. Slack receives Block Kit, Telegram receives formatted text with an inline keyboard, and GitHub receives GitHub Flavored Markdown:

```php
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Text;

$thread->send(
    Card::make('Refund request')
        ->withChildren(
            Text::make('**Order #1042** on the _Pro_ plan'),
            Fields::make(Field::make('Amount', '$49.00')),
            Actions::make(
                Button::make('approve-refund')->withLabel('Approve')->withValue('1042')->primary(),
                Button::make('deny-refund')->withLabel('Deny')->danger(),
            ),
        )
        ->withFallback('Refund request for order #1042'),
);
```

The fallback text appears in notifications and on surfaces that cannot render the card. The `Laravel\Converse\Cards` namespace provides these elements:

| Element | Description |
| --- | --- |
| `Text` | A Markdown text block |
| `Image` | An image with optional alt text |
| `Fields` / `Field` | Label and value pairs |
| `Table` | Headers, rows, and an optional caption |
| `Section` | A group of elements |
| `Divider` | A separator |
| `Link` | A link |
| `Actions` | A row of controls |
| `Button` | A button that sends an [action](#bot-events) |
| `LinkButton` | A button that opens a URL |
| `Select` / `RadioSelect` | A menu of options |

### Buttons

A clicked `Button` sends an `Action` event with its ID and value to `handleAction`. The `once` method disables the button after the first click:

```php
Button::make('approve-refund')->withLabel('Approve')->withValue('1042')->once();
```

To deliver a click to an external endpoint instead, use the `withCallbackUrl` method. Converse posts the action payload from a queued job:

```php
Button::make('approve-refund')
    ->withLabel('Approve')
    ->withCallbackUrl('https://example.com/webhooks/refunds');
```

To open a URL, use a `LinkButton`:

```php
LinkButton::make('View the order', 'https://example.com/orders/1042');
```

### Raw Platform Payloads

The `withRaw` method attaches a native payload for one platform. Every other platform renders the portable card:

```php
Card::make('Release notes')
    ->withChildren(Text::make('Version 2.0 has shipped.'))
    ->withRaw('slack', ['blocks' => [
        ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '*Version 2.0* has shipped.']],
    ]]);
```

GitHub takes the comment's Markdown in a `body` key:

```php
Card::make('Release notes')
    ->withChildren(Text::make('Version 2.0 has shipped.'))
    ->withRaw('github', ['body' => "> [!TIP]\n> **Version 2.0** has shipped."]);
```

## Attachments

Converse downloads incoming files once and stages them before any handler runs. The `attachments` method returns an `Attachment` for each staged file:

```php
foreach ($message->attachments() as $attachment) {
    $attachment->name();
    $attachment->mimeType();
    $attachment->store('exports/'.$attachment->name());
}
```

You may configure the staging disk, size limit, and MIME allow-list under the `attachments` key of your configuration file. The `unavailableAttachments` method returns the files Converse rejected.

To send a file, pass an `Attachment` to the `sendAttachment` method with an optional caption:

```php
use Laravel\Converse\Attachment;

$thread->sendAttachment(Attachment::fromStorage('reports/summary.pdf'), 'This month\'s summary.');

$thread->sendAttachment(Attachment::fromContents($csv, 'export.csv', 'text/csv'));
```

## AI Agents

Converse drives bots with [Laravel AI](https://github.com/laravel/ai) agents. Laravel AI is installed alongside Converse, and agents remember their conversations in Laravel AI's own tables. The `converse:install` command publishes that migration for you, unless it is already published or its tables already exist.

### Agent-Driven Bots

To create an agent that remembers its conversations, run the `make:bot` Artisan command with the `--agent` option. The command places the agent in `app/Ai/Agents`:

```shell
php artisan make:bot SupportAgent --agent
```

To register an agent-driven bot, pass any Laravel AI agent class to the `agent` method:

```php
use App\Ai\Agents\SupportAgent;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->connection('slack', 'telegram');
```

The agent answers mentions, direct messages, and subscribed threads, and Converse shows a typing indicator while it works. By default, the bot follows any thread it is mentioned in. To opt out, use the `unsubscribeFromMentions` method:

```php
Converse::agent('support', SupportAgent::class)
    ->connection('slack')
    ->unsubscribeFromMentions();
```

You may also choose the agent per message with a closure:

```php
Converse::agent('support', fn (Message $message) => $message->isDirectMessage()
    ? new ConciergeAgent
    : new SupportAgent
)->connection('slack');
```

On a web connection, the closure may also accept the user the chat belongs to, as described under [Web Chat](#web-chat).

When the agent uses Laravel AI's `RemembersConversations` trait, each thread continues one agent conversation across turns. If a user sends a message while the agent is still answering, Converse stops the run and starts a new turn with every pending message.

### Overriding Agent Behavior

To handle some events with code instead of the agent, register a [handler](#creating-handlers) with the `handler` method. Each contract the handler implements takes over that event type, and the agent handles the rest:

```php
Converse::agent('support', SupportAgent::class)
    ->handler(SupportBot::class)
    ->connection('slack');
```

A `HandlesFallback` handler runs only when the agent does not handle the event.

### Agent Tools

Agent-driven bots give the agent thread-aware tools for history, users, channels, attachments, reactions, and subscriptions. Converse registers only the tools a thread can use. A tool that needs a [capability](#capabilities), such as adding a reaction, registers only where the driver supports it, and a direct message gets no `ListUsers`, `GetChannel`, `Subscribe`, or `Unsubscribe` tool. A web agent gets none of the default tools, since a web chat has one user and no channel, and Converse's transcript does not hold the agent's turns.

You may remove more tools with the `withoutTools` method:

```php
use Laravel\Converse\Ai\Tools\Subscribe;

Converse::agent('support', SupportAgent::class)
    ->connection('slack')
    ->withoutTools([Subscribe::class]);
```

Any agent may add Converse tools from its `tools` method. Each category method narrows the toolset, so call one per spread:

```php
use Laravel\Converse\Facades\Converse;

public function tools(): iterable
{
    return [
        ...Converse::tools()->threadContext(),
        ...Converse::tools()->reactions(),
    ];
}
```

The `cards` toolset lets the agent send and edit [cards](#cards). It is not in the default set:

```php
return Converse::tools()->cards();
```

You may conditionally register a tool for a thread by implementing a `shouldRegister` method on the tool. Converse leaves the tool out unless the method returns `true`, whether the tool comes from Converse or from the agent's `tools` method. The container injects any other dependencies the method accepts:

```php
use Laravel\Ai\Contracts\Tool;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Thread;

class PinMessage implements Tool
{
    public function shouldRegister(Thread $thread): bool
    {
        return $thread->supports(Capability::EditMessage);
    }

    // ...
}
```

The agent may pass native payloads through the `raw` parameter, a JSON object keyed by platform. When a user clicks a control on an agent's card, the click returns to the agent as a new turn.

### Tool Approvals

To require a user's approval before a tool runs, use the `requireApproval` method. Converse pauses the run, sends an **Approve** and **Reject** card, and resumes the conversation after the decision:

```php
use Laravel\Converse\Ai\Tools\SendMessage;

public function tools(): iterable
{
    return Converse::tools()->messaging()->requireApproval(SendMessage::class);
}
```

> [!NOTE]
> Tool approvals require an agent with `RemembersConversations`. Pending approvals expire after the `approval_ttl` in your configuration file.

On platforms without buttons, a reply such as `yes`, `approve`, `no`, or `reject` from the requesting user decides the approval. The approval shows every argument in full. Converse does not run a tool whose request is too large for the platform to display, and says so in the thread instead. Converse dispatches `ApprovalRequested` and `ApprovalResolved` events, so you may audit every decision:

```php
use Laravel\Converse\Events\ApprovalResolved;

Event::listen(function (ApprovalResolved $event) {
    Log::info('Tool request resolved.', ['approved' => $event->isApproved()]);
});
```

A [custom driver](#custom-drivers) may present approvals its own way by overriding the `requestApproval` and `resolveApproval` methods.

### Scheduled Turns

A bot may start its own turns from the Laravel scheduler. Use the `schedule` method with a prompt, the `in` method for each destination, and any scheduler frequency:

```php
Converse::agent('support', SupportAgent::class)
    ->connection('slack')
    ->schedule('Summarize yesterday and flag anything unusual.')
    ->in('slack', '#general')
    ->weekdays()->dailyAt('09:00');
```

The `in` method accepts a channel ID, a `#channel` name, or an `@username` for a direct message. A bot with several schedules must name each one with the second argument of `schedule`.

> [!NOTE]
> Scheduled turns require a running scheduler and queue worker.

You may list schedules with `converse:schedule:list` and run one at once with `converse:schedule:run {bot} {name}`.

## Custom Drivers

You may add a platform using the `extend` method, typically in the `boot` method of a service provider:

```php
use Laravel\Converse\Facades\Converse;

Converse::extend('discord', fn (array $config) => new DiscordDriver($config));
```

Then, use the driver in a connection:

```php
'connections' => [
    'discord' => [
        'driver' => 'discord',
        'bot_token' => env('DISCORD_BOT_TOKEN'),
    ],
],
```

A driver extends `Laravel\Converse\Drivers\Driver` and implements interfaces from `Laravel\Converse\Contracts\Drivers` for each feature its platform supports:

| Interface | Purpose |
| --- | --- |
| `ReceivesWebhooks` | Verifies inbound webhooks. Without it, the webhook route answers 404. |
| `IssuesWebhookSecrets` | Tells `converse:webhook-secret` that the platform issues its own secret. |
| `SupportsEditMessages`, `SupportsAddReactions`, ... | Enables the matching [capability](#capabilities). |
| `SuppliesAgentHistory` | Tells Converse that its transcript does not hold the agent's turns, so agents get no `ListMessages` tool. |

A driver that downloads attachments may use the `downloader` method, which enforces trusted hosts, size limits, and timeouts:

```php
public function downloadAttachment(Attachment $attachment, int $maxBytes, int $timeout): string
{
    return $this->downloader()->fetch((string) $attachment->url(), [], $maxBytes, $timeout);
}
```

## Testing

The `Converse::fake` method replaces every connection with a fake that records outbound activity. You may push events through the full pipeline with the `incoming` method:

```php
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

test('the bot replies to a mention', function () {
    $fake = Converse::fake();

    Converse::incoming('support', Message::make(
        new Thread('slack', 'C0123456789'),
        'Hello @support',
        new User('U0000001', name: 'Jane'),
        now()->toDateTimeImmutable(),
    )->withMention());

    $fake->assertSent('Hello, Jane!');
});
```

The fake provides these assertions:

| Assertion | Negative |
| --- | --- |
| `assertSent` | `assertNotSent`, `assertNothingSent` |
| `assertSentCount` | |
| `assertEdited` | `assertNotEdited` |
| `assertDeleted` | `assertNotDeleted` |
| `assertReactionAdded` | `assertReactionNotAdded` |
| `assertReactionRemoved` | |
| `assertAttachmentSent` | `assertAttachmentNotSent` |
| `assertDirectMessageSent` | |
| `assertStatus` | |
| `assertApprovalRequested` | `assertNoApprovalRequested` |
| `assertApprovalResolved` | |

You may also inspect the `sent`, `edited`, `deleted`, `addedReactions`, `removedReactions`, and `statuses` methods directly.
