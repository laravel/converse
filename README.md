# Laravel Converse

- [Introduction](#introduction)
- [Installation](#installation)
- [Configuration](#configuration)
    - [Webhooks](#webhooks)
    - [Queues](#queues)
    - [Database and Cache](#database-and-cache)
- [Platforms](#platforms)
    - [Slack](#slack)
    - [Telegram](#telegram)
    - [GitHub](#github)
- [Defining Bots](#defining-bots)
    - [Chatting From the Terminal](#chatting-from-the-terminal)
    - [Debouncing Messages](#debouncing-messages)
    - [Middleware](#middleware)
- [AI Agents](#ai-agents)
    - [Agent Bots](#agent-bots)
    - [Agent Tools](#agent-tools)
    - [Tool Approvals](#tool-approvals)
    - [Scheduled Turns](#scheduled-turns)
    - [Prompting Agents](#prompting-agents)
- [Handlers](#handlers)
    - [Creating Handlers](#creating-handlers)
    - [Bot Events](#bot-events)
    - [Subscriptions](#subscriptions)
    - [Batched Messages](#batched-messages)
    - [Combining Agents and Handlers](#combining-agents-and-handlers)
- [Threads](#threads)
    - [Sending Messages](#sending-messages)
    - [Editing, Deleting, and Reacting](#editing-deleting-and-reacting)
    - [Typing Indicators](#typing-indicators)
    - [Thread Metadata](#thread-metadata)
    - [Message History](#message-history)
    - [Channels and Direct Messages](#channels-and-direct-messages)
    - [Capabilities](#capabilities)
- [Cards](#cards)
    - [Handling Button Clicks](#handling-button-clicks)
    - [Menus](#menus)
    - [Link Buttons](#link-buttons)
    - [Raw Platform Payloads](#raw-platform-payloads)
- [Attachments](#attachments)
- [Web Chat](#web-chat)
    - [Rendering the Chat](#rendering-the-chat)
    - [Running Web Turns](#running-web-turns)
    - [Paginating Messages](#paginating-messages)
    - [Starting New Threads](#starting-new-threads)
    - [Sending Messages From the Browser](#sending-messages-from-the-browser)
    - [Approving Tools in the Browser](#approving-tools-in-the-browser)
    - [Handling Errors](#handling-errors)
    - [Identifying Web Users](#identifying-web-users)
    - [Allowing Guests](#allowing-guests)
- [Custom Drivers](#custom-drivers)
- [Pruning Threads](#pruning-threads)
- [Testing](#testing)
    - [Testing Web Chats](#testing-web-chats)

<a name="introduction"></a>
## Introduction

[Laravel Converse](https://github.com/laravel/converse) provides a simple, unified API for building chat bots that communicate via Slack, Telegram, GitHub, and your own application's web pages. You write your bot once, and Converse will handle each platform's webhooks, threads, and message formats.

For example, you might build a support bot that answers questions in your team's Slack channels, replies to new GitHub issues, and chats with customers on your application's help page. Converse also integrates with the [Laravel AI SDK](/docs/{{version}}/ai-sdk), so an AI agent may answer your bot's messages while Converse manages the agent's conversation memory, typing indicators, [tools](#agent-tools), and [tool approvals](#tool-approvals).

If you are starting a new application, [Agent Kit](/docs/{{version}}/agent-kit) includes Converse and the AI SDK, already configured.

<a name="installation"></a>
## Installation

Converse requires PHP 8.4 or higher. To get started, install Converse into your project using the Composer package manager:

```shell
composer require laravel/converse
```

Next, you should run the `converse:install` Artisan command:

```shell
php artisan converse:install
```

The `converse:install` command will publish Converse's configuration file, the `routes/bot.php` file where you will register your bots, and the Converse and AI SDK migrations. The command will also create an `Assistant` agent in your application's `app/Ai/Agents` directory, register the agent as the `assistant` bot, and offer to run your database migrations.

During installation, the command will first ask if you plan to build a web chat. If you answer yes, the command will register the `assistant` bot on the `web` connection and, in an Inertia application that uses Vue or React, scaffold the chat described in the [web chat documentation](#web-chat). Otherwise, the `assistant` bot will not listen on any platform until you add its connections to your `routes/bot.php` file. If you would like to skip the web chat question entirely, you may pass the `--without-web` option.

The `Assistant` agent uses the AI SDK's default provider, so you should add your provider's credentials, such as the `OPENAI_API_KEY` environment variable, as described in the [AI SDK documentation](/docs/{{version}}/ai-sdk#configuration).

> [!WARNING]
> Converse handles incoming messages on your queue, so your bots will not reply unless a [queue worker](/docs/{{version}}/queues#running-the-queue-worker) is running.

<a name="configuration"></a>
## Configuration

Converse's configuration file is located at `config/converse.php`. Within this file, you will find a `connections` array. Each connection pairs a driver with the credentials for one platform account. By default, the configuration file includes a connection for each supported platform:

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

Since each connection represents a single account, you may define several connections that use the same driver, such as two Slack connections for two different Slack workspaces. The configuration file also contains a `web` connection, which is covered in the [web chat documentation](#web-chat).

<a name="webhooks"></a>
### Webhooks

Each bot receives webhooks for each of its connections at the following URL:

```text
{APP_URL}/converse/{bot}/{connection}
```

For example, a bot named `support` will receive Slack webhooks at `/converse/support/slack`. Converse will verify and acknowledge each webhook immediately. Then, the webhook will be handled on your queue.

A bot only receives webhooks for the connections it was [registered](#defining-bots) with in your `routes/bot.php` file. Converse will respond to any other webhook with a `404` status code, including a platform's verification request, so you should register the bot on the platform's connection before configuring the platform.

<a name="queues"></a>
### Queues

By default, Converse uses your application's default queue connection and queue name. If you would like to use another queue connection or queue name, you may set the `CONVERSE_QUEUE_CONNECTION` and `CONVERSE_QUEUE_NAME` environment variables:

```ini
CONVERSE_QUEUE_CONNECTION=redis
CONVERSE_QUEUE_NAME=converse
```

By default, Converse's queued jobs, which answer your bots' messages, will time out after 60 seconds. If your agents need more time to answer, such as when they invoke several slow tools, you may increase the value of the `CONVERSE_PROCESSING_TIMEOUT` environment variable. When increasing this value, you should ensure that both the `CONVERSE_PROCESSING_LOCK_TTL` value and your queue connection's [`retry_after`](/docs/{{version}}/queues#job-expiration) value are greater than the timeout:

```ini
CONVERSE_PROCESSING_TIMEOUT=180
CONVERSE_PROCESSING_LOCK_TTL=210
```

Web chats use the `web` connection's `run_timeout` option instead, as described in the [web chat documentation](#running-web-turns).

<a name="database-and-cache"></a>
### Database and Cache

Converse stores threads and their messages using your application's default database connection. In addition, Converse uses your application's default cache store to coordinate your bots' replies, such as by locking each thread while the bot is answering it. Therefore, the cache store must support [atomic locks](/docs/{{version}}/cache#atomic-locks), and when your queue workers run on more than one server, every worker should use the same cache store. If you would like Converse to use another database connection or cache store, you may set the `CONVERSE_DB_CONNECTION` and `CONVERSE_CACHE_STORE` environment variables:

```ini
CONVERSE_DB_CONNECTION=pgsql
CONVERSE_CACHE_STORE=redis
```

<a name="platforms"></a>
## Platforms

Converse includes drivers for Slack, Telegram, and GitHub. Each platform requires its own credentials and webhook configuration.

<a name="slack"></a>
### Slack

Slack sends a verification request to your webhook URL when you create a Slack App, so your application should be available at a public HTTPS URL, with your bot [registered on the `slack` connection](#webhooks), before you create the app. While developing, you may expose your local application using a tunnel such as `ngrok`.

To create the Slack App, open [api.slack.com/apps](https://api.slack.com/apps) and click **Create New App**. Choose **From a manifest**, and select your workspace. Then, paste the following manifest, replacing `support` with your bot's name and each URL with your bot's [webhook URL](#webhooks):

```json
{
    "display_information": {
        "name": "support"
    },
    "features": {
        "app_home": {
            "home_tab_enabled": false,
            "messages_tab_enabled": true,
            "messages_tab_read_only_enabled": false
        },
        "bot_user": {
            "display_name": "support",
            "always_online": true
        },
        "agent_view": {
            "agent_description": "Answers questions from the support team."
        },
        "slash_commands": [
            {
                "command": "/support",
                "url": "https://example.com/converse/support/slack",
                "description": "Talk to the support bot",
                "should_escape": false
            }
        ]
    },
    "oauth_config": {
        "scopes": {
            "bot": [
                "app_mentions:read",
                "assistant:write",
                "channels:history",
                "channels:read",
                "chat:write",
                "chat:write.public",
                "commands",
                "files:read",
                "files:write",
                "groups:history",
                "groups:read",
                "im:history",
                "im:read",
                "im:write",
                "mpim:history",
                "mpim:read",
                "reactions:read",
                "reactions:write",
                "users:read"
            ]
        },
        "pkce_enabled": false
    },
    "settings": {
        "event_subscriptions": {
            "request_url": "https://example.com/converse/support/slack",
            "bot_events": [
                "app_mention",
                "message.channels",
                "message.groups",
                "message.im",
                "message.mpim",
                "reaction_added",
                "reaction_removed"
            ]
        },
        "interactivity": {
            "is_enabled": true,
            "request_url": "https://example.com/converse/support/slack"
        },
        "org_deploy_enabled": false,
        "socket_mode_enabled": false,
        "token_rotation_enabled": false,
        "is_mcp_enabled": false
    }
}
```

Agent bots do not answer slash commands, so your bot will only answer the manifest's `/support` command if you attach a [handler](#combining-agents-and-handlers) that implements the `HandlesCommands` contract.

Once the Slack App has been created, Slack will warn you that the request URL is not verified. This warning is expected, since Converse rejects Slack's verification request until you add the Slack App's signing secret to your application.

Next, install the Slack App in your workspace. Copy the "Bot User OAuth Token" from the **Install App** page and the "Signing Secret" from the **Basic Information** page, and add both values to your application's environment variables:

```ini
SLACK_BOT_TOKEN=xoxb-your-bot-token
SLACK_WEBHOOK_SECRET=your-signing-secret
```

Once you have redeployed your application, click **Click here to verify** in the warning on the **App Manifest** page. Slack will send the verification request again, and Converse will answer it.

Finally, invite the bot to each channel it should read by sending `/invite @support` in the channel. The bot receives direct messages without an invitation. If you change the Slack App's scopes in the future, you should reinstall the Slack App in your workspace.

<a name="telegram"></a>
### Telegram

To create a Telegram bot, send `/newbot` to [@BotFather](https://t.me/botfather). Then, add the bot's token and its username, without the `@`, to your application's `.env` file:

```ini
TELEGRAM_BOT_TOKEN=123456789:your-bot-token
TELEGRAM_BOT_USERNAME=support_bot
```

Converse verifies each Telegram webhook using a secret that you register with Telegram. You may generate this secret using the `converse:webhook-secret` Artisan command, which will write the secret to your `.env` file:

```shell
php artisan converse:webhook-secret telegram
```

Next, register the bot's webhook URL and secret with Telegram, replacing the token, the URL, and the secret with your own values:

```shell
curl -X POST "https://api.telegram.org/bot<your-bot-token>/setWebhook" \
    -d "url=https://example.com/converse/support/telegram" \
    -d "secret_token=<your-webhook-secret>" \
    -d "allowed_updates=[\"message\",\"edited_message\",\"channel_post\",\"edited_channel_post\",\"callback_query\",\"message_reaction\"]"
```

By default, Telegram's privacy mode limits a bot to the group messages meant for it, such as commands and replies to the bot's messages. If you would like your bot to receive every group message, send `/setprivacy` to BotFather, choose "Disable", and then remove the bot from each group and add it back. In addition, Telegram only sends reaction events to bots that are group administrators.

On Telegram, each chat is a channel. In a group with topics enabled, each topic is a thread. Otherwise, the whole chat is a single thread.

<a name="github"></a>
### GitHub

On GitHub, the repository is the channel, each issue or pull request is a thread, and each comment is a message. Your bot posts comments as a GitHub App.

Converse verifies each GitHub webhook using a secret that you add to your GitHub App. You may generate this secret using the `converse:webhook-secret` Artisan command, which will write the secret to your `.env` file:

```shell
php artisan converse:webhook-secret github
```

<a name="creating-a-github-app"></a>
#### Creating a GitHub App

To create the GitHub App, open **Settings > Developer settings > GitHub Apps** for your user or organization and click **New GitHub App**. Then, configure the app with the following settings:

<div class="content-list" markdown="1">

- **Webhook URL**: Your bot's [webhook URL](#webhooks), such as `https://example.com/converse/support/github`.
- **Webhook secret**: The value of your `GITHUB_WEBHOOK_SECRET` environment variable.
- **Repository permissions**: "Read and write" for **Issues** and **Pull requests**, and "Read-only" for **Metadata**.
- **Subscribe to events**: **Issues**, **Issue comment**, **Pull request**, and **Pull request review comment**.
- **Where can this GitHub App be installed?**: "Any account" if the app should serve accounts other than your own.

</div>

Once the app has been created, copy its "App ID" and click **Generate a private key**. Then, install the app on the repositories your bot serves, and add the App ID and the private key to your application's `.env` file. You should wrap the key in double quotes so that the value may span several lines. Alternatively, you may set the variable to a `file://` URL that points to the key file:

```ini
GITHUB_APP_ID=123456
GITHUB_PRIVATE_KEY="-----BEGIN RSA PRIVATE KEY-----
MIIEpAIBAAKCAQEA...
-----END RSA PRIVATE KEY-----"

# Or...
GITHUB_PRIVATE_KEY=file:///path/to/your-app.private-key.pem
```

If your repositories are hosted on GitHub Enterprise Server, you may set the `GITHUB_API_URL` environment variable to your instance's API URL:

```ini
GITHUB_API_URL=https://github.example.com/api/v3
```

<a name="github-platform-differences"></a>
#### GitHub Platform Differences

The body of an issue or pull request is the first message in its thread. Comments on the "Files changed" tab of a pull request form their own threads, so your bot's reply will appear under the review comment it answers. Converse treats both `@{slug}` and `@{slug}[bot]` as mentions of your bot, where `{slug}` is your GitHub App's slug.

GitHub renders comments as GitHub Flavored Markdown. Converse posts a plain string as literal text, so Markdown characters will be escaped and `@` handles will not notify anyone. To format a comment or mention a user, you should send a [`Markdown` instance](#sending-messages). [Cards](#cards) are also rendered as Markdown. Link buttons become links, and other controls become bold labels.

Since GitHub does not offer buttons, [tool approval](#tool-approvals) requests ask the user to reply with a word such as `approve` or `reject`. The reply may mention the bot, such as `@support approve`.

Your bot may add and remove the eight reactions GitHub offers, which correspond to the following `Emoji` enum cases: `ThumbsUp`, `ThumbsDown`, `Laugh`, `Thinking`, `Heart`, `Party`, `Rocket`, and `Eyes`. However, GitHub does not send reaction events to your bot. In addition, your bot may edit the body of an issue or pull request, but it may not delete it. The [capabilities](#capabilities) table lists the other features GitHub does not support.

<a name="defining-bots"></a>
## Defining Bots

Bots are registered in your application's `routes/bot.php` file using the `Converse` facade. Each bot has a name, the connections it listens on, and either an AI agent or a handler that answers its messages. A bot answered by an agent is an "agent bot", while a bot answered by your own code is a "handler bot":

```php
use App\Ai\Agents\SupportAgent;
use App\Bots\DeployBot;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->connection('slack', 'telegram');

Converse::bot('deploy', DeployBot::class)
    ->connection('slack');
```

Each time a bot answers the new messages in a thread is known as a "turn". Converse will only run one turn per thread at a time.

You may list every registered bot using the `converse:list` Artisan command:

```shell
php artisan converse:list
```

<a name="chatting-from-the-terminal"></a>
### Chatting From the Terminal

While building your bot, you may chat with it from your terminal using the `converse:chat` Artisan command:

```shell
php artisan converse:chat support
```

Chatting from the terminal does not require a chat platform, a deployment, or a queue worker. For agent bots, the command also displays each tool the agent invokes.

Each line you type reaches the bot as a direct message. Since the handler generated by the `make:bot` command only implements `HandlesMentions`, you should also implement `HandlesDirectMessages`, `HandlesMessages`, or `HandlesFallback` before chatting with a handler bot.

A line that starts with `/` reaches the bot as a slash command, except for the chat's own commands, which you may list by typing `/help`. To leave the chat, type `exit` or press the escape key. The command will then display the conversation's ID, which you may pass to the `--thread` option to resume the conversation later.

If your application only registers one bot, you may omit the bot's name. In addition, you may pass a message as the second argument. The command will send the message, display the bot's reply, and exit:

```shell
php artisan converse:chat support "Where is my order?"
```

<a name="debouncing-messages"></a>
### Debouncing Messages

Users often send several short messages one after another. If you would like your bot to wait a number of seconds after a message arrives before starting a turn, so that the turn includes the messages sent in the meantime, you may use the `debounce` method:

```php
use App\Ai\Agents\SupportAgent;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->connection('slack')
    ->debounce(3);
```

If you would like every bot to wait before starting a turn, you may set the `CONVERSE_PROCESSING_DEBOUNCE` environment variable to the number of seconds instead.

<a name="middleware"></a>
### Middleware

Middleware may inspect, change, or drop a bot event before your bot receives it. To create middleware, run the `make:bot-middleware` Artisan command. The new middleware will be placed in your application's `app/Bots/Middleware` directory:

```shell
php artisan make:bot-middleware EnsureUserIsEmployee
```

To pass the event deeper into your bot, you should invoke the `$next` closure with the event. To drop the event, you may return `null` without invoking the closure:

```php
<?php

namespace App\Bots\Middleware;

use Closure;
use Laravel\Converse\Contracts\BotEvent;

class EnsureUserIsEmployee
{
    /**
     * Handle an incoming bot event.
     */
    public function handle(BotEvent $event, Closure $next): mixed
    {
        if (! in_array($event->user()->id(), config('services.slack.employees', []))) {
            return null;
        }

        return $next($event);
    }
}
```

Once your middleware has been defined, you may attach it to a bot using the `middleware` method, which accepts class names, closures, and middleware instances:

```php
use App\Ai\Agents\SupportAgent;
use App\Bots\Middleware\EnsureUserIsEmployee;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->connection('slack')
    ->middleware(EnsureUserIsEmployee::class);
```

For example, if you would like a bot to only answer direct messages, you may pass a closure that drops every other event:

```php
use App\Ai\Agents\SupportAgent;
use Closure;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->connection('slack')
    ->middleware(function (BotEvent $event, Closure $next) {
        return $event->isDirectMessage() ? $next($event) : null;
    });
```

When several messages arrive during a turn, Converse [batches](#batched-messages) them into the next turn. Your middleware will only receive the newest message of the batch, while an agent receives every message.

Middleware also runs for [scheduled](#scheduled-turns) and [prompted](#prompting-agents) turns, whose user is anonymous, so the `EnsureUserIsEmployee` middleware above would drop them. You may detect these turns using the message's `isScheduled` method.

<a name="ai-agents"></a>
## AI Agents

Any agent written with the [Laravel AI SDK](/docs/{{version}}/ai-sdk) may answer a bot's messages. Converse includes the AI SDK as a dependency, and the `converse:install` command publishes the migrations that agents need to remember their conversations.

<a name="agent-bots"></a>
### Agent Bots

You may create an agent using the AI SDK's `make:agent` Artisan command. Typically, an agent that talks in a chat should use the AI SDK's [`RemembersConversations`](/docs/{{version}}/ai-sdk#remembering-conversations) trait, so that each thread remembers its earlier messages. If you would like to create an agent that already uses the trait, you may pass the `--agent` option to Converse's `make:bot` command:

```shell
php artisan make:bot SupportAgent --agent
```

Once registered as a bot using the `agent` method, the agent will answer mentions, direct messages, and messages in subscribed threads, and Converse will show a typing indicator while the agent works. Unlike a handler bot, an agent bot does not wait for the current turn to finish. If a user sends a message while the agent is answering, Converse will stop the turn and start a new one with every waiting message. However, stopping a turn will not undo the work of any tool the agent has already invoked.

On Slack, Telegram, and the `converse:chat` command, agent bots do not answer slash commands. If you would like your bot to respond to slash commands, you may [combine the agent with a handler](#combining-agents-and-handlers) that implements the `HandlesCommands` contract. On the `web` connection, a message that starts with `/` is only treated as a slash command when the bot's handler implements `HandlesCommands`. Otherwise, the message reaches the agent as an ordinary message.

By default, an agent bot subscribes to each thread it is mentioned in, so follow-up messages do not need another mention. If you would like to disable this behavior, you may invoke the `unsubscribeFromMentions` method:

```php
use App\Ai\Agents\SupportAgent;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->connection('slack')
    ->unsubscribeFromMentions();
```

Sometimes you may wish to choose the agent for each turn. To accomplish this, you may pass a closure to the `agent` method. The closure will receive the current thread:

```php
use App\Ai\Agents\ConciergeAgent;
use App\Ai\Agents\SupportAgent;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;

Converse::agent('support', fn (Thread $thread) => $thread->isDirectMessage()
    ? new ConciergeAgent
    : new SupportAgent
)->connection('slack');
```

The closure may also receive the newest event by declaring a `$message` argument. For example, you may pass the user who sent the event to your agent. On scheduled and [prompted](#prompting-agents) turns, this user is anonymous:

```php
use App\Ai\Agents\SupportAgent;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', fn (BotEvent $message) => new SupportAgent($message->user()))
    ->connection('slack');
```

On the [`web` connection](#web-chat), the closure may also receive the user the chat belongs to by declaring a `$participant` argument. Typically, this is your application's authenticated user, so you may pass the user to your agent and its tools, such as to only return the user's own records:

```php
use App\Ai\Agents\Assistant;
use App\Models\User;
use Laravel\Converse\Facades\Converse;

Converse::agent('assistant', fn (?User $participant) => new Assistant($participant))
    ->connection('web');
```

> [!WARNING]
> Web turns run on your queue, where no user is authenticated, so `auth()->user()` will return `null` within your agent and its tools. Instead, you should pass the `$participant` to your agent. The `$participant` will be `null` for [guests](#allowing-guests) and on other connections.

<a name="agent-tools"></a>
### Agent Tools

Converse provides each agent bot with tools that act on the current thread. Using these tools, the agent may read the thread's messages, look up users and channels, download attachments, add and remove reactions, and subscribe to or unsubscribe from the thread. The tools are organized into groups:

<div class="overflow-auto">

| Group | Tools | Enabled by Default |
| --- | --- | --- |
| `threadContext` | `ListMessages`, `ListUsers`, `GetUser`, `GetChannel`, `DownloadAttachment` | Yes |
| `reactions` | `AddReaction`, `RemoveReaction` | Yes |
| `subscriptions` | `Subscribe`, `Unsubscribe` | Yes |
| `messaging` | `SendMessage`, `EditMessage`, `DeleteMessage`, `UpdateStatus` | No |
| `cards` | `SendCard`, `EditCard` | No |

</div>

Converse only registers the tools that the current thread may use. For example, the reaction tools are only registered when the platform supports [reactions](#capabilities), and agents do not receive the `ListUsers`, `GetChannel`, `Subscribe`, or `Unsubscribe` tools in direct messages. Since a web chat has a single user and no channel, agents on the `web` connection do not receive any of the default tools.

If you would like to remove some of the default tools from an agent bot, you may use the `withoutTools` method:

```php
use App\Ai\Agents\SupportAgent;
use Laravel\Converse\Ai\Tools\Subscribe;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->connection('slack')
    ->withoutTools([Subscribe::class]);
```

The `messaging` and `cards` groups are disabled by default. To give them to your agent, return them from the agent's `tools` method. Each group may be retrieved using the method of the same name on the object returned by the `Converse::tools` method:

```php
use Laravel\Converse\Facades\Converse;

/**
 * Get the tools available to the agent.
 *
 * @return Tool[]
 */
public function tools(): iterable
{
    return [
        ...Converse::tools()->messaging(),
        ...Converse::tools()->cards(),
    ];
}
```

The card tools allow the agent to send [cards](#cards) with buttons. When a user clicks one of these buttons, the click will reach the agent as a new turn. If you would like to handle these clicks using your own code instead, you may [combine the agent with a handler](#combining-agents-and-handlers) that implements the `HandlesActions` contract. Tool approval buttons will continue to be handled by Converse.

On Slack, you may also return the `SendEphemeralMessage` tool from your agent's `tools` method, which sends a message that only the user who started the turn may see. Unlike the grouped tools, the tool [requires approval](#tool-approvals) by default. If you would like the agent to send ephemeral messages without asking, you may invoke the tool's `withoutApproval` method:

```php
use Laravel\Converse\Ai\Tools\Slack\SendEphemeralMessage;

/**
 * Get the tools available to the agent.
 *
 * @return Tool[]
 */
public function tools(): iterable
{
    return [
        (new SendEphemeralMessage)->withoutApproval(),
    ];
}
```

You may also conditionally register your own tools by defining a `shouldRegister` method on the tool. The method receives the current thread, and Converse will only provide the tool to the agent when the method returns `true`. Any other dependencies type-hinted on the method will be injected by the [service container](/docs/{{version}}/container):

```php
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Thread;

/**
 * Determine if the tool should be registered for the given thread.
 */
public function shouldRegister(Thread $thread): bool
{
    return $thread->supports(Capability::EditMessage);
}
```

Outside of a Converse turn, such as during an eval, the `shouldRegister` method is not invoked and the tool is always registered. However, the groups returned by `Converse::tools` will be empty, since their tools require a thread.

<a name="using-the-current-thread-in-tools"></a>
#### Using the Current Thread in Tools

Your own tools may also interact with the current thread, such as by sending a card. You may access the thread by resolving the `Laravel\Converse\ThreadContext` class from the [service container](/docs/{{version}}/container) and invoking its `thread` method. The `thread` method will return `null` when the agent is running outside of a Converse turn, such as during an eval:

```php
use App\Models\Order;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\ThreadContext;
use Stringable;

/**
 * Execute the tool.
 */
public function handle(Request $request): Stringable|string
{
    $thread = app(ThreadContext::class)->thread();

    if ($thread === null) {
        return 'This tool may only be used in a chat.';
    }

    $order = Order::findOrFail($request['order_id']);

    $thread->send(
        Card::make("Order #{$order->id}")
            ->withChildren(Text::make("**Total:** {$order->total}"))
            ->withFallback("Order #{$order->id}"),
    );

    return 'The order card was sent.';
}
```

<a name="tool-approvals"></a>
### Tool Approvals

When an agent bot invokes a tool that [requires approval](/docs/{{version}}/ai-sdk#human-tool-approval), Converse will pause the turn and send the user a card with **Approve** and **Reject** buttons. Once the user decides, Converse will resume the turn. Your own tools that require approval work this way without any additional configuration.

> [!NOTE]
> Tool approvals require an agent that uses the `RemembersConversations` trait.

The tools in Converse's groups do not require approval by default. If you would like to require approval for some of them, you may pass their class names to the group's `requireApproval` method:

```php
use Laravel\Converse\Ai\Tools\SendMessage;
use Laravel\Converse\Facades\Converse;

/**
 * Get the tools available to the agent.
 *
 * @return Tool[]
 */
public function tools(): iterable
{
    return [
        ...Converse::tools()->messaging()->requireApproval(SendMessage::class),
    ];
}
```

If you invoke the `requireApproval` method without any arguments, every tool in the group that supports approval will require it. The `threadContext` tools and the `UpdateStatus` tool never require approval.

Only the user whose message started the turn may approve or reject the request. On [scheduled](#scheduled-turns) and [prompted](#prompting-agents) turns, any user in the thread may respond. In addition to clicking a button, a user may respond by replying with a word such as `yes`, `approve`, `no`, or `reject`. On platforms without buttons, replying is the only way to respond to the request.

The approval request displays each of the tool's arguments in full. If the arguments are too large for the platform to display, Converse will not run the tool and will inform the user in the thread instead.

On chat platforms, a pending approval will expire after one hour by default. You may change this duration, in seconds, using the `CONVERSE_PROCESSING_APPROVAL_TTL` environment variable:

```ini
CONVERSE_PROCESSING_APPROVAL_TTL=7200
```

When an approval is requested or resolved on a chat platform, Converse dispatches the `ApprovalRequested` and `ApprovalResolved` [events](/docs/{{version}}/events), which you may listen for to record each decision. Typically, these listeners should be registered in the `boot` method of your application's `AppServiceProvider`:

```php
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Laravel\Converse\Events\ApprovalResolved;

/**
 * Bootstrap any application services.
 */
public function boot(): void
{
    Event::listen(function (ApprovalResolved $event) {
        Log::info('Tool approval resolved.', ['approved' => $event->isApproved()]);
    });
}
```

On the `web` connection, the browser displays and answers approval requests instead, as described in the [web chat documentation](#approving-tools-in-the-browser).

<a name="scheduled-turns"></a>
### Scheduled Turns

An agent bot may start its own turns using Laravel's [task scheduler](/docs/{{version}}/scheduling). You may schedule a turn by passing a prompt and an optional name to the `schedule` method, followed by a destination to the `in` method. Then, you may chain any of the scheduler's [frequency methods](/docs/{{version}}/scheduling#schedule-frequency-options):

```php
use App\Ai\Agents\SupportAgent;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->connection('slack')
    ->schedule('Summarize yesterday and flag anything unusual.', 'daily-summary')
    ->in('slack', '#general')
    ->weekdays()
    ->dailyAt('09:00');
```

The `in` method accepts a channel ID or a channel name such as `#general`. On Slack, the method also accepts a username such as `@taylor`, which will send the turn as a direct message. You may invoke the `in` method more than once to send the turn to several destinations. Since the bot must already listen on the given connection, you should invoke the `connection` method before the `in` method.

When the prompt only asks for a report under a condition, such as "Post the failed deployments, if there are any", the agent may decide that there is nothing to report. In this case, Converse will not send a message.

If a user replies in a thread that the bot started, such as the thread of a scheduled turn, the agent will answer without requiring a mention.

If you would like to disable every schedule, such as on your local machine, you may set the `CONVERSE_SCHEDULES_ENABLED` environment variable to `false`.

By default, schedules use your application's timezone. You may change the timezone of every schedule using the `CONVERSE_SCHEDULES_TIMEZONE` environment variable, or chain the `timezone` method onto a single schedule:

```php
->weekdays()
->dailyAt('09:00')
->timezone('Europe/Lisbon');
```

If you omit the schedule's name, the schedule will be named after the bot. Since a bot may not have two schedules with the same name, you should name each schedule when a bot has more than one.

> [!NOTE]
> Scheduled turns require a running [scheduler](/docs/{{version}}/scheduling#running-the-scheduler) and queue worker.

You may list your bots' schedules using the `converse:schedule:list` Artisan command. In addition, you may dispatch a schedule to your queue immediately by passing the bot's name and the schedule's name to the `converse:schedule:run` Artisan command:

```shell
php artisan converse:schedule:list

php artisan converse:schedule:run support daily-summary
```

<a name="prompting-agents"></a>
### Prompting Agents

Sometimes you may wish to start a turn when something happens in your application, such as from an event listener or a queued job. To accomplish this, you may invoke the `prompt` method on a thread retrieved from the agent bot. Like scheduled turns, the turn will be handled on your queue:

```php
use Laravel\Converse\Facades\Converse;

Converse::bot('support')
    ->thread('slack', '#deployments')
    ->prompt("Deployment {$deployment->id} failed. Find out why and tell the team.");
```

You may also pass a `key` argument to the `prompt` method. Converse will ignore any later prompt with the same key in the same thread, ensuring that a retried job does not start the turn twice:

```php
->prompt('Summarize the incident.', key: "incident-{$incident->id}");
```

If a turn is already running in the thread, the prompted turn will wait for it to finish instead of stopping it. As with scheduled turns, Converse will not send a message when the agent decides that there is nothing to report.

<a name="handlers"></a>
## Handlers

Handler bots answer messages using your own code instead of an AI agent. For example, a handler bot might run a deployment when a user types `/deploy`, or post a card when a new order needs review.

<a name="creating-handlers"></a>
### Creating Handlers

To create a handler, run the `make:bot` Artisan command. The new handler will be placed in your application's `app/Bots` directory:

```shell
php artisan make:bot DeployBot
```

Handlers are resolved via the [service container](/docs/{{version}}/container), so you may type-hint any dependencies you need in a handler's constructor. A handler receives an event by implementing the matching contract:

```php
<?php

namespace App\Bots;

use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\HandlesMentions;

class DeployBot implements HandlesMentions
{
    /**
     * Handle a message that mentions the bot.
     */
    public function handleMention(Message $message): void
    {
        $message->thread()->send('Hello, '.($message->user()->name() ?? 'there').'!');
    }
}
```

Converse provides the following handler contracts, each of which lives within the `Laravel\Converse\Contracts` namespace:

<div class="overflow-auto">

| Contract | Method | Receives |
| --- | --- | --- |
| `HandlesDirectMessages` | `handleDirectMessage` | Messages sent directly to the bot. |
| `HandlesSubscribedMessages` | `handleSubscribedMessage` | Messages in [subscribed threads](#subscriptions). |
| `HandlesMentions` | `handleMention` | Messages that mention the bot. |
| `HandlesMessages` | `handleMessage` | Any other message. |
| `HandlesMessageUpdates` | `handleMessageUpdate` | Edited messages. |
| `HandlesMessageDeletions` | `handleMessageDeletion` | Deleted messages. |
| `HandlesCommands` | `handleCommand` | Slash commands. |
| `HandlesActions` | `handleAction` | Button clicks and menu selections. |
| `HandlesReactions` | `handleReaction` | Emoji reactions. |
| `HandlesFallback` | `handleFallback` | Any event that no other method handles. |

</div>

If a message matches more than one contract, only the first matching method in the table above will be invoked. Converse will ignore any events triggered by your bot itself.

<a name="bot-events"></a>
### Bot Events

Converse passes the following bot events from the `Laravel\Converse\BotEvents` namespace to your handlers. Each bot event's `thread` method returns the event's [thread](#threads):

<div class="overflow-auto">

| Event | Methods |
| --- | --- |
| `Message` | `id`, `text`, `user`, `sentAt`, `isMention`, `isDirectMessage`, `isEdited`, `isScheduled`, `attachments`, `batch`, `others`, `addReaction`, `removeReaction` |
| `Command` | `command`, `text`, `user` |
| `Action` | `actionId`, `value`, `messageId`, `user` |
| `Reaction` | `emoji`, `is`, `isAdded`, `messageId`, `user` |
| `MessageUpdated` | `message` |
| `MessageDeleted` | `messageId`, `deletedAt` |

</div>

The `user` method of an event returns a `Laravel\Converse\User` instance, which provides the `id`, `name`, `username`, `isBot`, and `isAnonymous` methods. The `name` and `username` methods return `null` when the platform does not provide the value, while the `isAnonymous` method returns `true` for the user of a scheduled turn or a guest.

The `command` method of a `Command` event returns the command's name without its leading slash:

```php
use App\Jobs\DeployApplication;
use Laravel\Converse\BotEvents\Command;

/**
 * Handle a slash command.
 */
public function handleCommand(Command $command): void
{
    match ($command->name()) {
        'deploy' => DeployApplication::dispatch($command->thread()),
        default => $command->thread()->send("Unknown command [/{$command->name()}]."),
    };
}
```

Since each platform names emoji differently, you should use the `is` method to compare a reaction to a case of the `Emoji` enum:

```php
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Enums\Emoji;

/**
 * Handle an emoji reaction.
 */
public function handleReaction(Reaction $reaction): void
{
    if ($reaction->is(Emoji::ThumbsUp) && $reaction->isAdded()) {
        // ...
    }
}
```

<a name="subscriptions"></a>
### Subscriptions

If you would like your handler to receive every later message in a thread without another mention, you may invoke the thread's `subscribe` method. Converse will then send each new message in the thread to your handler's `handleSubscribedMessage` method:

```php
use Laravel\Converse\BotEvents\Message;

/**
 * Handle a message that mentions the bot.
 */
public function handleMention(Message $message): void
{
    $message->thread()->subscribe();
}
```

You may unsubscribe from a thread using the `unsubscribe` method. In addition, you may determine if the bot is subscribed to a thread using the `isSubscribed` method.

<a name="batched-messages"></a>
### Batched Messages

Messages that arrive during a handler bot's turn, or while the bot is [debouncing](#debouncing-messages), will be held until the next turn. When that turn starts, your handler will receive the newest message. If you would like to read every message in the turn, oldest first, you may use the message's `batch` method:

```php
foreach ($message->batch() as $turnMessage) {
    // ...
}
```

The `others` method returns the same messages without the newest one.

<a name="combining-agents-and-handlers"></a>
### Combining Agents and Handlers

If you would like an agent bot to handle some events with your own code, you may pass a handler to the agent bot's `handler` method:

```php
use App\Ai\Agents\SupportAgent;
use App\Bots\SupportBot;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->handler(SupportBot::class)
    ->connection('slack');
```

The handler will receive each type of bot event covered by the contracts it implements. The agent will receive the remaining mentions, direct messages, messages in subscribed threads and in threads the bot started, button clicks, and [scheduled](#scheduled-turns) and [prompted](#prompting-agents) turns. If the handler implements the `HandlesFallback` contract, its `handleFallback` method will only receive the events that the agent does not handle.

However, the `HandlesMessages` contract receives every message that the handler's other methods do not, including mentions and direct messages. When the handler implements `HandlesMessages`, the agent will only answer button clicks and scheduled and prompted turns.

<a name="threads"></a>
## Threads

A `Laravel\Converse\Thread` instance represents one thread on a platform, such as a Slack thread or a GitHub issue. Within a tool, you may access the current thread using the [thread context](#using-the-current-thread-in-tools).

If you would like to post outside of a turn, such as from a queued job, you may retrieve a thread using the bot's `thread` method. The `thread` method accepts a connection name, a channel ID or name, and an optional thread ID. When the thread ID is omitted, messages will be posted to the channel itself, which is not supported on GitHub:

```php
use Laravel\Converse\Facades\Converse;

$channel = Converse::bot('support')->thread('slack', '#support');

$thread = Converse::bot('support')->thread('slack', '#support', '1712345678.000100');

$issue = Converse::bot('support')->thread('github', 'laravel/converse', '42');
```

The `bot` method returns any registered bot, whether it is an agent bot or a handler bot. Like the `in` method of a [schedule](#scheduled-turns), the `thread` method will resolve a channel name such as `#support` to its ID.

<a name="sending-messages"></a>
### Sending Messages

The `send` method accepts a string, a `Markdown` instance, or a [card](#cards), and returns a `SentMessage` instance:

```php
use Laravel\Converse\Markdown;

$thread->send('Deployment complete.');

$thread->send(Markdown::make('**Deployed**. See the [release notes](https://example.com).'));
```

To mention a user, you may include the result of the `mention` method in a `Markdown` message:

```php
$thread->send(Markdown::make('Reviewed by '.$thread->mention($message->user())));
```

The `sendEphemeral` method sends a message that is only visible to the user who triggered the event. On platforms without ephemeral messages, Converse will send the user a direct message instead. Outside of a turn, you should pass the recipient as the second argument:

```php
$message->thread()->sendEphemeral('Only you can see this message.');

$thread->sendEphemeral('Only you can see this message.', $userId);
```

Since GitHub supports neither ephemeral messages nor direct messages, the `sendEphemeral` method will throw an `UnsupportedCapabilityException` on GitHub.

<a name="editing-deleting-and-reacting"></a>
### Editing, Deleting, and Reacting

You may edit, delete, and react to the `SentMessage` instance returned by the `send` method:

```php
use Laravel\Converse\Enums\Emoji;

$sent = $thread->send('Working on it...');

$sent->edit('All done!');
$sent->addReaction(Emoji::ThumbsUp);
$sent->removeReaction(Emoji::ThumbsUp);
$sent->delete();
```

You may also react to the message your handler receives, such as to show that your bot has seen it:

```php
$message->addReaction(Emoji::Eyes);
```

When you only have a message's ID, such as the `messageId` of an `Action` or `Reaction` event, you may pass the ID to the thread's `edit`, `delete`, `addReaction`, and `removeReaction` methods:

```php
$thread->edit($messageId, 'All done!');

$thread->addReaction($messageId, Emoji::ThumbsUp);
```

In addition to an `Emoji` case, reactions accept an emoji character or a shortcode, such as `'👀'` or `'eyes'`. However, each platform limits the reactions your bot may use. The `ThumbsUp`, `ThumbsDown`, `Heart`, `Party`, and `Eyes` cases work on Slack, Telegram, and GitHub.

> [!NOTE]
> Telegram allows one reaction per message from your bot, so a new reaction will replace the previous one.

<a name="typing-indicators"></a>
### Typing Indicators

The `updateStatus` method shows the platform's typing indicator, while the `clearStatus` method hides it. Slack and the `converse:chat` command will also display the status text you provide, or "is thinking..." when you do not provide any text. However, Slack only displays statuses inside a thread, and Telegram ignores the text. On platforms without typing indicators, such as GitHub, both methods will have no effect:

```php
$thread->updateStatus('Searching the docs...');

$thread->clearStatus();
```

<a name="thread-metadata"></a>
### Thread Metadata

Each thread stores metadata in your database, allowing your bot to keep state between turns:

```php
$thread->putMeta('step', 'awaiting-order-number');

$step = $thread->meta('step', 'start');

$thread->forgetMeta('step');
```

The second argument of the `meta` method is the default value, which will be returned when the thread has no value for the given key.

<a name="message-history"></a>
### Message History

The `messages` method returns up to 500 of the thread's messages, newest first. To retrieve older messages, you may pass the ID of the oldest message you have read as the `cursor` argument. On platforms that do not provide message history, such as Telegram, Converse will return the messages it stored for the thread instead:

```php
foreach ($thread->messages(limit: 20) as $message) {
    // ...
}

$older = $thread->messages(limit: 20, cursor: $message->id());
```

In addition, the `users` method returns the users who took part in the thread, excluding bots, while the `attachments` method returns every attachment Converse stored for the thread. You may retrieve a user's details using the `getUser` method, which returns `null` on platforms that do not support looking up users:

```php
$user = $thread->getUser($userId);
```

<a name="channels-and-direct-messages"></a>
### Channels and Direct Messages

If you would like to post in the channel instead of the thread, you may use the `forChannel` method, which returns a thread for the channel that contains the current thread. Since GitHub comments always belong to an issue or pull request, channel threads are not available on GitHub:

```php
$thread->forChannel()->send('Deployment v2.0 is live.');
```

The `channel` method returns a `Channel` instance with `id`, `name`, `memberCount`, and `isDirectMessage` methods. Values that the platform does not provide are `null`.

You may send a user a direct message using the bot's `directMessage` method:

```php
use Laravel\Converse\Facades\Converse;

Converse::bot('support')
    ->directMessage('slack', $userId)
    ->send('Your export is ready.');
```

On Telegram, your bot may only send a direct message to a user who has already started a chat with the bot.

<a name="capabilities"></a>
### Capabilities

Each platform supports a different set of features. If you edit, delete, react, send an attachment, send an ephemeral message, or send a direct message on a platform that does not support the feature, Converse will throw an `UnsupportedCapabilityException`. You may check for support beforehand using the `supports` method and the `Capability` enum:

```php
use Laravel\Converse\Enums\Capability;

if ($thread->supports(Capability::EditMessage)) {
    $sent->edit('Updated.');
}
```

The following table lists the most common cases of the `Capability` enum and the platforms that support each one:

<div class="overflow-auto">

| Capability | Slack | Telegram | GitHub |
| --- | --- | --- | --- |
| `EditMessage` | Yes | Yes | Yes |
| `DeleteMessage` | Yes | Yes | Yes |
| `AddReaction` | Yes | Yes | Yes |
| `RemoveReaction` | Yes | Yes | Yes |
| `UpdateStatus` | Yes | Yes | No |
| `SendAttachment` | Yes | Yes | No |
| `DownloadAttachment` | Yes | Yes | No |
| `SendEphemeralMessage` | Yes | No | No |
| `OpenDirectMessage` | Yes | Yes | No |
| `ListMessages` | Yes | No | Yes |
| `GetUser` | Yes | No | Yes |
| `GetChannel` | Yes | Yes | Yes |

</div>

<a name="cards"></a>
## Cards

Cards are structured messages that each driver renders in the platform's own format. Slack receives Block Kit blocks, Telegram receives a formatted message with an inline keyboard, and GitHub receives GitHub Flavored Markdown. On the `web` connection, cards only display their fallback text, so their buttons and menus are not shown:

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
                Button::make('approve-refund')
                    ->withLabel('Approve')
                    ->withValue('1042')
                    ->primary(),
                Button::make('deny-refund')
                    ->withLabel('Deny')
                    ->withValue('1042')
                    ->danger(),
            ),
        )
        ->withFallback('Refund request for order #1042'),
);
```

Slack displays the fallback text in notifications, while the other platforms display it when the card has no visible content. When you do not provide fallback text, Converse will use the card's title. The `Laravel\Converse\Cards` namespace contains the following elements:

<div class="overflow-auto">

| Element | Description |
| --- | --- |
| `Text` | A block of Markdown text. |
| `Image` | An image with optional alt text. |
| `Fields` and `Field` | Pairs of labels and values. |
| `Table` | Headers, rows, and an optional caption. |
| `Section` | A group of elements. |
| `Divider` | A separator. |
| `Link` | A link. |
| `Actions` | A row of controls. |
| `Button` | A button that sends an action to your bot. |
| `LinkButton` | A button that opens a URL. |
| `Select` and `RadioSelect` | A menu of options. |

</div>

Cards and their elements are immutable. Each method that changes them, such as `withLabel` or `primary`, returns a new instance, so you should chain these methods or assign the result to a variable.

Converse will throw an `InvalidCardException` when a card exceeds a limit. For example, an `Actions` element may contain up to 25 controls, and a `Select` up to 100 options.

<a name="handling-button-clicks"></a>
### Handling Button Clicks

When a user clicks a `Button`, Converse will invoke the `handleAction` method of your handler with an `Action` event. Your handler should implement the `HandlesActions` contract. The event's `actionId` method returns the button's ID, while its `value` method returns the button's value. Typically, you should edit the card once the click has been handled, such as by removing its buttons:

```php
use App\Models\Order;
use Laravel\Converse\BotEvents\Action;

/**
 * Handle a button click or menu selection.
 */
public function handleAction(Action $action): void
{
    if ($action->actionId() !== 'approve-refund') {
        return;
    }

    Order::findOrFail($action->value())->refund();

    if ($action->messageId() !== null) {
        $action->thread()->edit($action->messageId(), "Refund for order #{$action->value()} approved.");
    }
}
```

If you would like to send a click to another application instead of your handler, you may use the `withCallbackUrl` method. Converse will post each click to the given HTTPS URL from a queued job. The URL must resolve to a public IP address. If you would like to only deliver the first click, you may invoke the `once` method:

```php
use Laravel\Converse\Cards\Button;

Button::make('approve-refund')
    ->withLabel('Approve')
    ->withCallbackUrl('https://example.com/webhooks/refunds')
    ->once();
```

Each request contains a JSON body with the `type`, `actionId`, `value`, `user`, `threadId`, `messageId`, and `deliveryId` fields. The `deliveryId` value, which is also sent in the `Converse-Delivery` header, stays the same when a failed delivery is retried, so you may use it to ignore duplicate deliveries.

Converse stores each callback button in your cache for 30 days. After the first click on a `once` button, or after the button expires, a click will reach your bot as an ordinary `Action` event, so your `handleAction` method should ignore the actions it does not recognize.

Each request is signed using the `CONVERSE_CALLBACKS_SIGNING_SECRET` environment variable. When this variable is empty, the secret is the full value of your application's `APP_KEY` variable, including the `base64:` prefix. The receiving application should store the same secret, such as in a `services.converse.signing_secret` configuration value, and verify each request's `Converse-Signature` header. The header contains `v1=` followed by an HMAC SHA-256 signature of the `Converse-Timestamp` header, the `Converse-Nonce` header, and the raw request body, joined by periods:

```php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/refunds', function (Request $request) {
    $payload = $request->header('Converse-Timestamp').'.'.$request->header('Converse-Nonce').'.'.$request->getContent();

    $signature = 'v1='.hash_hmac('sha256', $payload, config('services.converse.signing_secret'));

    abort_unless(hash_equals($signature, (string) $request->header('Converse-Signature')), 403);

    // ...
});
```

<a name="menus"></a>
### Menus

A `Select` or `RadioSelect` element also sends an `Action` event when the user picks an option. The event's `actionId` method returns the menu's ID, while its `value` method returns the chosen option's value:

```php
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Select;

Actions::make(
    Select::make('priority')
        ->withPlaceholder('Choose a priority')
        ->option('High', 'high')
        ->option('Low', 'low'),
);
```

Slack renders a `Select` as a dropdown menu and a `RadioSelect` as radio buttons. Telegram renders each option as a button, while GitHub lists the options as text.

<a name="link-buttons"></a>
### Link Buttons

If you would like a button to open a URL, you may use a `LinkButton`. Unlike a `Button`, a `LinkButton` does not send an `Action` event to your bot:

```php
use Laravel\Converse\Cards\LinkButton;

LinkButton::make('View the order', 'https://example.com/orders/1042');
```

<a name="raw-platform-payloads"></a>
### Raw Platform Payloads

If you would like to send a platform's own message format instead of the rendered card, you may pass the driver's name and the raw payload to the `withRaw` method. Other platforms will continue to render the card:

```php
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Text;

Card::make('Release notes')
    ->withChildren(Text::make('Version 2.0 has shipped.'))
    ->withRaw('slack', ['blocks' => [
        ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '*Version 2.0* has shipped.']],
    ]]);
```

For GitHub, the raw payload's `body` key contains the comment's Markdown:

```php
->withRaw('github', ['body' => "> [!TIP]\n> **Version 2.0** has shipped."]);
```

<a name="attachments"></a>
## Attachments

Before your bot receives a message, Converse will download and store each file attached to the message. You may access the stored files using the message's `attachments` method:

```php
foreach ($message->attachments() as $attachment) {
    $name = $attachment->name();
    $mimeType = $attachment->mimeType();
    $contents = $attachment->contents();

    $attachment->store('exports/'.$name);
}
```

By default, Converse stores up to 5 files per message, each up to 10 MB, and only allows images, PDF files, plain text files, and CSV files. Converse checks each file's MIME type against the file's contents. You may change these limits using the `attachments` options in your application's `config/converse.php` configuration file, where the allowed MIME types may contain wildcards such as `image/*`.

Files that fail these checks will not be stored. However, you may determine which files were skipped using the message's `unavailableAttachments` method, and each skipped file's `unavailable` method returns the reason. Since GitHub does not send attachments to your bot, the `attachments` method always returns an empty collection on GitHub.

> [!WARNING]
> Since your users upload these files, Converse will refuse to store them on a publicly accessible disk.

You may send a file by passing an `Attachment` instance and an optional caption to the `sendAttachment` method:

```php
use Laravel\Converse\Attachment;

$thread->sendAttachment(Attachment::fromStorage('reports/summary.pdf'), "This month's summary.");

$thread->sendAttachment(Attachment::fromPath(storage_path('app/exports/orders.csv')));

$thread->sendAttachment(Attachment::fromContents($csv, 'export.csv', 'text/csv'));
```

<a name="web-chat"></a>
## Web Chat

In addition to chat platforms, Converse may serve a chat within your own application's pages. A web chat consists of a bot on the `web` connection and the `Chat` component from the `@laravel/converse-react` or `@laravel/converse-vue` package.

If you answered yes to the web chat question when running the `converse:install` command, the chat has already been scaffolded for you. The command registered the `assistant` bot on the `web` connection, published a chat page, added the `/chat` routes, and offered to install and build the frontend package using your application's package manager.

<a name="rendering-the-chat"></a>
### Rendering the Chat

If you did not scaffold the chat during installation, you may set it up yourself. First, add the `web` connection to your bot:

```php
use App\Ai\Agents\Assistant;
use Laravel\Converse\Facades\Converse;

Converse::agent('assistant', Assistant::class)
    ->connection('web');
```

An agent on the `web` connection must use the AI SDK's `RemembersConversations` trait, since Converse reads the messages that the browser displays from the agent's stored conversation.

Of course, handler bots also work on the `web` connection. On this connection, every message is a direct message. When the handler implements neither `HandlesDirectMessages` nor `HandlesMessages`, these messages will reach its `handleMention` method.

The `web` connection registers routes for sending messages, streaming the thread's events, and cancelling a turn. These routes use the middleware in the connection's `middleware` configuration option, which is `['web']` by default. Your [bot middleware](#middleware) will run for web turns as well.

Next, pass the result of the `Converse::chat` method to your page. The result contains the authenticated user's latest thread with the bot, along with the URLs of the bot's routes. Since a chat belongs to the [authenticated user](#identifying-web-users), you should add the `auth` middleware to the page's route. Unless you [allow guests](#allowing-guests), when no user is authenticated, the `chat` method will throw an `AuthenticationException` and the bot's routes will respond with a `401` status code:

```php
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Laravel\Converse\Facades\Converse;

Route::get('/chat', function () {
    return Inertia::render('Chat', [
        'chat' => Converse::chat('assistant'),
    ]);
})->middleware('auth')->name('chat');
```

Then, install the package for your frontend:

```shell tab=React
npm install @laravel/converse-react
```

```shell tab=Vue
npm install @laravel/converse-vue
```

Finally, render the `Chat` component. The component receives the chat from your page and provides the thread's `messages`, along with a `composer` that holds the text the user is typing. The composer's `submit` function will send the draft and clear the input. In addition, the `isAwaitingContent` function returns `true` while an answer has started but has no content yet, so you may display a "Thinking..." indicator:

```tsx tab=React
import { Chat } from "@laravel/converse-react";
import type { ChatPayload } from "@laravel/converse-react";

export default function ChatPage({ chat }: { chat: ChatPayload }) {
    return (
        <Chat chat={chat}>
            {({ messages, composer, isAwaitingContent }) => (
                <>
                    {messages.map((message) => (
                        <div key={message.id}>
                            <strong>{message.role}</strong>
                            <p>{isAwaitingContent(message) ? "Thinking..." : message.content}</p>
                        </div>
                    ))}

                    <form
                        onSubmit={(event) => {
                            event.preventDefault();
                            composer.submit();
                        }}
                    >
                        <input
                            value={composer.draft}
                            onChange={(event) => composer.setDraft(event.target.value)}
                        />

                        <button type="submit">Send</button>
                    </form>
                </>
            )}
        </Chat>
    );
}
```

```vue tab=Vue
<script setup lang="ts">
import { Chat } from "@laravel/converse-vue";
import type { ChatPayload } from "@laravel/converse-vue";

defineProps<{ chat: ChatPayload }>();
</script>

<template>
    <Chat :chat v-slot="{ messages, composer, isAwaitingContent }">
        <div v-for="message in messages" :key="message.id">
            <strong>{{ message.role }}</strong>
            <p>{{ isAwaitingContent(message) ? "Thinking..." : message.content }}</p>
        </div>

        <form @submit.prevent="composer.submit()">
            <input v-model="composer.draft" />

            <button type="submit">Send</button>
        </form>
    </Chat>
</template>
```

The chat's `status` value contains the chat's current state, which may be `ready`, `submitted`, `streaming`, `resuming`, or `error`. For example, you may display a loading indicator while the status is `submitted` or `streaming`. Since the messages a user sends during a turn are [queued](#sending-messages-from-the-browser) by default, you do not need to disable the form while the bot is answering.

Each message's `content` property contains the message's full text. When a turn uses tools or reasoning, you may render the message's `parts` property instead, which lists the message's parts in the order they arrived.

Converse sends Markdown to the browser, not HTML. While an answer is still arriving, its Markdown may be incomplete, such as a link that has not been closed yet. To display it, you may use the package's `renderStreamingMarkdown` function, which escapes the text and returns an HTML string that you may render using `dangerouslySetInnerHTML` in React or `v-html` in Vue:

```tsx tab=React
import { renderStreamingMarkdown } from "@laravel/converse-react";

{messages.map((message) => (
    <div
        key={message.id}
        dangerouslySetInnerHTML={{ __html: renderStreamingMarkdown(message.content) }}
    />
))}
```

```vue tab=Vue
<script setup lang="ts">
import { renderStreamingMarkdown } from "@laravel/converse-vue";
</script>

<template>
    <div
        v-for="message in messages"
        :key="message.id"
        v-html="renderStreamingMarkdown(message.content)"
    />
</template>
```

<a name="scrolling-the-transcript"></a>
#### Scrolling the Transcript

By default, the `Chat` component scrolls each new prompt to the top of the transcript and holds it there while the answer arrives. For this to work, you should pass the `composer.container` value to your scrollable element as its `ref`, add the package's `promptAttribute` to each user message, and render an empty element with the `composer.spacerStyle` style at the end of the scrollable element. The chat scaffolded by the `converse:install` command already does this:

```tsx tab=React
import { promptAttribute } from "@laravel/converse-react";

<div ref={composer.container} className="overflow-y-auto">
    {messages.map((message) => (
        <div key={message.id} {...(message.role === "user" ? { [promptAttribute]: "" } : {})}>
            {message.content}
        </div>
    ))}

    <div style={composer.spacerStyle} />
</div>
```

```vue tab=Vue
<script setup lang="ts">
import { promptAttribute } from "@laravel/converse-vue";
</script>

<template>
    <div :ref="composer.container" class="overflow-y-auto">
        <div
            v-for="message in messages"
            :key="message.id"
            v-bind="message.role === 'user' ? { [promptAttribute]: '' } : {}"
        >
            {{ message.content }}
        </div>

        <div :style="composer.spacerStyle" />
    </div>
</template>
```

If you would like to leave the scroll position alone, such as for a chat in a sidebar, you may pass `false` to the `anchorPrompts` prop of the `Chat` component.

<a name="running-web-turns"></a>
### Running Web Turns

The `web` connection is defined in your application's `config/converse.php` configuration file:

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

By default, Converse will dispatch each web turn to your queue, so a [queue worker](/docs/{{version}}/queues#running-the-queue-worker) must be running. A turn may run for the number of seconds in the `run_timeout` option, which replaces the `CONVERSE_PROCESSING_TIMEOUT` value for web turns.

> [!WARNING]
> The [`retry_after`](/docs/{{version}}/queues#job-expiration) value of your queue connection must be greater than the `run_timeout` value. Otherwise, Converse will throw an exception when a user sends a message.

When the `queue` option is `false`, or your queue connection uses the `sync` driver, Converse will run the turn after sending the response, so you do not need a queue worker. Running a turn after the response requires a server that runs PHP-FPM, such as [Laravel Herd](https://herd.laravel.com) or a server provisioned by [Laravel Forge](https://forge.laravel.com), since the `php artisan serve` command is unable to finish a response early. When a turn runs after the response, the `run_timeout` option is not enforced.

<a name="streaming-and-polling"></a>
#### Streaming and Polling

By default, the browser reads each turn's events from a stream, which occupies a PHP worker for as long as the turn is active. If you would like to answer chats without occupying a worker, you may set the `CONVERSE_WEB_TRANSPORT` environment variable to `poll`:

```ini
CONVERSE_WEB_TRANSPORT=poll
```

When polling, the browser will request the thread's new events every `poll_interval` seconds, and answers will arrive in batches instead of token by token. You may also choose the transport for a single bot using the bot's `poll` or `stream` method. Both methods accept an interval in seconds:

```php
use App\Ai\Agents\Assistant;
use Laravel\Converse\Facades\Converse;

Converse::agent('assistant', Assistant::class)
    ->connection('web')
    ->poll(5);
```

Converse limits each user to following a thread's stream 10 times per minute, so one visitor may not occupy your workers by opening the same stream many times. Polling and catching up on a thread are not limited. You may change this limit by defining the `converse-stream` [rate limiter](/docs/{{version}}/routing#rate-limiting) within the `boot` method of your application's `AppServiceProvider`:

```php
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

RateLimiter::for('converse-stream', function (Request $request) {
    return $request->boolean('follow', true)
        ? Limit::perMinute(5)->by(($request->user()?->id ?: $request->ip()).'|'.$request->route('thread'))
        : Limit::none();
});
```

Your limiter receives every request for a thread's stream, so you should return `Limit::none()` for requests that only catch up on the thread.

<a name="paginating-messages"></a>
### Paginating Messages

When your application uses Inertia 3, `Converse::chat` sends the newest 50 messages of the thread as an Inertia scroll prop. You may change the number of messages using the `perPage` method:

```php
'chat' => Converse::chat('assistant')->perPage(20),
```

To load older messages as the user scrolls up, pass the chat's `infiniteScrollProps` to Inertia's `InfiniteScroll` component, placing only the messages inside the component:

```tsx tab=React
import { InfiniteScroll } from "@inertiajs/react";

<Chat chat={chat}>
    {({ messages, infiniteScrollProps }) => {
        const transcript = messages.map((message) => (
            <article key={message.id}>{message.content}</article>
        ));

        return infiniteScrollProps ? (
            <InfiniteScroll {...infiniteScrollProps}>{transcript}</InfiniteScroll>
        ) : (
            transcript
        );
    }}
</Chat>
```

```vue tab=Vue
<script setup lang="ts">
import { InfiniteScroll } from "@inertiajs/vue3";
</script>

<template>
    <Chat :chat v-slot="{ messages, infiniteScrollProps }">
        <InfiniteScroll v-if="infiniteScrollProps" v-bind="infiniteScrollProps">
            <article v-for="message in messages" :key="message.id">
                {{ message.content }}
            </article>
        </InfiniteScroll>

        <template v-else>
            <article v-for="message in messages" :key="message.id">
                {{ message.content }}
            </article>
        </template>
    </Chat>
</template>
```

Without Inertia, `infiniteScrollProps` is `null` and the chat only contains the newest page of messages. The chat may be converted to an array or JSON, so you may also pass it to a Blade view or return it from a route.

<a name="starting-new-threads"></a>
### Starting New Threads

The `new` argument of the `Converse::chat` method starts a new thread instead of continuing the latest one. To offer a "New conversation" button, you may add a route that flashes `new_conversation` to the session and redirects back to the chat. Then, pass the flashed value to the `new` argument:

```php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Laravel\Converse\Facades\Converse;

Route::get('/chat', function (Request $request) {
    return Inertia::render('Chat', [
        'chat' => Converse::chat('assistant', new: $request->session()->has('new_conversation')),
    ]);
})->middleware('auth')->name('chat');

Route::post('/chat/new', function () {
    return to_route('chat')->with('new_conversation', true);
})->middleware('auth')->name('chat.new');
```

Since the flashed value only lasts for one request, the chat will start one new thread. Once the user has sent a message in that thread, reloading the page will continue it.

On Inertia pages, you should render the button within Inertia's `Form` component and reset the `chat.messages` prop when the form is submitted. Otherwise, since the `InfiniteScroll` component keeps its position across visits to the same page, the new thread would display the older messages of the previous thread:

```tsx tab=React
import { Form } from "@inertiajs/react";

<Form action="/chat/new" method="post" options={{ reset: ["chat.messages"] }}>
    <button type="submit">New conversation</button>
</Form>
```

```vue tab=Vue
<script setup lang="ts">
import { Form } from "@inertiajs/vue3";
</script>

<template>
    <Form action="/chat/new" method="post" :options="{ reset: ['chat.messages'] }">
        <button type="submit">New conversation</button>
    </Form>
</template>
```

<a name="sending-messages-from-the-browser"></a>
### Sending Messages From the Browser

In addition to the composer, you may send a message yourself by passing its text to the chat's `send` function. By default, the messages a user sends during a turn will be held in the browser and sent when the turn finishes. The chat's `queued` value contains these waiting messages. Since they only exist in the browser, reloading the page will discard them.

You may change this behavior using the `queue` prop of the `Chat` component, which accepts one of the following values:

<div class="content-list" markdown="1">

- `queue`: Hold the message until the current turn finishes. This is the default.
- `drop`: Discard the message.
- `interrupt`: Stop the current turn and send the message.

</div>

For example, to interrupt the current turn when the user sends a message:

```tsx tab=React
<Chat chat={chat} queue="interrupt">
```

```vue tab=Vue
<Chat :chat queue="interrupt">
```

When a message is dropped, the `send` function resolves to `false`. When a turn is interrupted, it will stop at its next event. However, you will still be billed for the tokens your AI provider has already generated.

You may also stop a turn yourself using the `cancel` function. The partial answer will remain on screen.

A chat only reads the thread while a turn is running, so the messages a user sends from another tab or device will appear after the next send or page reload. If you would like to display them sooner, you may invoke the chat's `sync` function, such as on an interval or when the window regains focus.

<a name="approving-tools-in-the-browser"></a>
### Approving Tools in the Browser

When a [tool requires approval](#tool-approvals), the message's `status` property becomes `awaiting_approval`, and its `approvals` property lists each tool call that is waiting. You should render the approvals on the message that requested them, invoking the `approve` or `reject` function with the approval's ID:

```tsx tab=React
<Chat chat={chat}>
    {({ messages, can, approve, reject, streaming }) =>
        messages.map((message) => (
            <article key={message.id}>
                <p>{message.content}</p>

                {can.approve &&
                    message.approvals.map((approval) => (
                        <div key={approval.id}>
                            <p>{approval.tool}</p>
                            {approval.reason && <p>{approval.reason}</p>}

                            <button disabled={streaming} onClick={() => approve(approval.id)}>
                                Approve
                            </button>

                            <button disabled={streaming} onClick={() => reject(approval.id)}>
                                Reject
                            </button>
                        </div>
                    ))}
            </article>
        ))
    }
</Chat>
```

```vue tab=Vue
<Chat :chat v-slot="{ messages, can, approve, reject, streaming }">
    <article v-for="message in messages" :key="message.id">
        <p>{{ message.content }}</p>

        <template v-if="can.approve">
            <div v-for="approval in message.approvals" :key="approval.id">
                <p>{{ approval.tool }}</p>
                <p v-if="approval.reason">{{ approval.reason }}</p>

                <button :disabled="streaming" @click="approve(approval.id)">Approve</button>
                <button :disabled="streaming" @click="reject(approval.id)">Reject</button>
            </div>
        </template>
    </article>
</Chat>
```

Since handler bots do not pause for approval, the `can.approve` value is `false` for them.

When a turn waits on several tool calls, you should answer all of them at once using the chat's `respond` function, which accepts a decision keyed by each approval's ID:

```ts
await respond({
    "call-1": { action: "approve" },
    "call-2": { action: "reject" },
});
```

<a name="handling-errors"></a>
### Handling Errors

When a request fails, the message remains on screen and the chat's `error` value contains the error message. You may send the failed request again using the `retry` function, or dismiss the error using the `clearError` function. However, since handler bots do not replay failed turns, you should check the `can.retry` value before offering to retry.

If you would like to run code whenever a request fails, you may pass an `onError` function to the `Chat` component:

```tsx tab=React
<Chat chat={chat} onError={(error) => console.error(error)}>
```

```vue tab=Vue
<Chat :chat :on-error="(error) => console.error(error)">
```

<a name="identifying-web-users"></a>
### Identifying Web Users

By default, a web chat belongs to the user authenticated by your application's default guard. If you would like to use a different guard, such as the guard for your administration panel, you may set the `guard` option of the `web` connection. Then, you should protect the page that renders the chat using the same guard, such as with the `auth:admin` middleware:

```php
'guard' => 'admin',
```

If a chat should belong to something other than the authenticated user, such as the user's current team member, you may provide a closure to the `Converse` facade's `resolveUsersUsing` method. The closure receives the incoming request and the name of the web connection. Typically, this method should be invoked in the `boot` method of your application's `AppServiceProvider`:

```php
use App\Models\TeamMember;
use Illuminate\Http\Request;
use Laravel\Converse\Facades\Converse;

/**
 * Bootstrap any application services.
 */
public function boot(): void
{
    Converse::resolveUsersUsing(function (Request $request, string $connection): ?TeamMember {
        return $request->user()?->currentTeamMember;
    });
}
```

The resolver should return an Eloquent model or an object with an `id` property. Since the resolver determines whose chat a request may access, it should only return a user that the request is allowed to chat as. When a resolver is defined, the `guard` option is ignored, so you should retrieve the user from the guard you need, such as `$request->user('admin')`.

On the `web` connection, the `user` method of each bot event returns the resolved user, built from the user's identifier and `name` attribute. If you would like to customize the user that is provided to your bots, you may define a `toConverseUser` method on your `User` model, or on the model returned by your resolver:

```php
use Laravel\Converse\User as ConverseUser;

/**
 * Get the Converse representation of the user.
 */
public function toConverseUser(): ConverseUser
{
    return new ConverseUser(
        id: (string) $this->getKey(),
        name: $this->name,
        username: $this->email,
    );
}
```

<a name="allowing-guests"></a>
### Allowing Guests

By default, Converse refuses chats from visitors who are not signed in. If you would like to allow guests to chat, you may set the `guests` option of the `web` connection to `true`. Since a guest chat runs your agent for anyone who visits your page, you should also rate limit the connection's routes:

```php
'middleware' => ['web', 'throttle:30,1'],
'guests' => true,
```

The `auth` and `verified` middleware will reject guests before they reach Converse, so you should remove these middleware from the route of the page that renders the chat. A guest's chat belongs to the guest's session, and the `user` method of each bot event will return an anonymous user.

You may also allow guests for a single bot using the `allowGuests` method. This method takes precedence over the `guests` option of each web connection the bot uses:

```php
use App\Ai\Agents\SalesAgent;
use Laravel\Converse\Facades\Converse;

Converse::agent('sales', SalesAgent::class)
    ->connection('web')
    ->allowGuests();
```

Or, you may pass `false` to refuse guests even when the connection allows them:

```php
use App\Ai\Agents\BillingAgent;
use Laravel\Converse\Facades\Converse;

Converse::agent('billing', BillingAgent::class)
    ->connection('web')
    ->allowGuests(false);
```

<a name="custom-drivers"></a>
## Custom Drivers

If you would like to support another chat platform, you may register a custom driver using the `Converse` facade's `extend` method. Typically, this method should be invoked in the `boot` method of your application's `AppServiceProvider`:

```php
use App\Bots\Drivers\DiscordDriver;
use Laravel\Converse\Facades\Converse;

/**
 * Bootstrap any application services.
 */
public function boot(): void
{
    Converse::extend('discord', fn ($app, array $config) => new DiscordDriver($config));
}
```

Once the driver has been registered, you may use it within a connection in your application's `config/converse.php` configuration file:

```php
'connections' => [
    'discord' => [
        'driver' => 'discord',
        'bot_token' => env('DISCORD_BOT_TOKEN'),
    ],
],
```

A driver extends the `Laravel\Converse\Drivers\Driver` class and defines an `events` method, which converts a webhook payload into bot events, along with a `sendMessage` method. To receive webhooks, the driver must also implement the `ReceivesWebhooks` interface, whose `verify` method determines if an incoming request is authentic:

```php
<?php

namespace App\Bots\Drivers;

use Illuminate\Http\Request;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\ReceivesWebhooks;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;

class DiscordDriver extends Driver implements ReceivesWebhooks
{
    /**
     * Determine if the incoming webhook is authentic.
     */
    public function verify(Request $request): bool
    {
        // ...
    }

    /**
     * Convert the webhook payload into bot events.
     */
    public function events(array $payload): iterable
    {
        // ...
    }

    /**
     * Send a message to the given thread.
     */
    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        // ...
    }
}
```

The driver's configuration array is available via the `$this->config` property.

The `events` method should yield a bot event for each message in the payload. To let Converse ignore duplicate webhooks, you should give each message its platform ID using the `withId` method, and give each bot event the platform's event ID using the `withEventId` method. In addition, the bot's own messages should be marked using the `isSelf` argument of their `User`, so that Converse ignores them:

```php
use DateTimeImmutable;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

/**
 * Convert the webhook payload into bot events.
 */
public function events(array $payload): iterable
{
    $author = $payload['author'];

    yield Message::make(
        new Thread($this->connection(), $payload['channel_id']),
        $payload['content'],
        new User($author['id'], name: $author['username'], isSelf: $author['id'] === $this->config['bot_id']),
        new DateTimeImmutable($payload['timestamp']),
    )->withId($payload['id'])->withEventId($payload['event_id']);
}
```

For each feature the platform supports, a driver implements the matching interface from the `Laravel\Converse\Contracts\Drivers` namespace. Each interface enables the matching [capability](#capabilities). For example, the `SupportsEditMessages` interface enables `Capability::EditMessage`. In addition, a driver may implement the following interfaces:

<div class="content-list" markdown="1">

- `SupportsCreateInlineResponses`: The platform expects an immediate answer to some webhooks, such as a verification challenge. The driver's `createInlineResponse` method may return the response to send.
- `SuppliesAgentHistory`: Agents receive their history from elsewhere, such as their remembered conversation, so Converse will not provide them with the `ListMessages` tool.

</div>

<a name="pruning-threads"></a>
## Pruning Threads

Converse keeps threads and web chat events for the number of days in the `CONVERSE_STORAGE_RETENTION` environment variable, which defaults to 60. A thread will be pruned, along with its messages and stored attachments, once it has had no activity for that many days and has no subscription. Converse does not prune the conversations that the AI SDK stores for your agents.

The `Thread` and `ThreadEvent` models are [prunable](/docs/{{version}}/eloquent#pruning-models). However, since the `model:prune` command only finds the models in your application's `app/Models` directory, you should pass Converse's models to the command when scheduling it in your application's `routes/console.php` file:

```php
use Illuminate\Support\Facades\Schedule;
use Laravel\Converse\Models\Thread;
use Laravel\Converse\Models\ThreadEvent;

Schedule::command('model:prune', [
    '--model' => [ThreadEvent::class, Thread::class],
])->daily();
```

<a name="testing"></a>
## Testing

When testing your bots, you typically will not want to send messages to Slack or Telegram. You may use the `Converse` facade's `fake` method to record what your bots send instead of sending it. Then, you may send an incoming event to your bot using the `incoming` method and make assertions against the fake.

Since Converse stores incoming messages in your database and handles them on your queue, your tests should use the `RefreshDatabase` trait and the `sync` queue driver:

```php tab=Pest
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

test('the bot replies to a mention', function () {
    $fake = Converse::fake();

    Converse::incoming('deploy', Message::make(
        new Thread('slack', 'C0123456789'),
        'Hello @deploy',
        new User('U0000001', name: 'Jane'),
        now()->toDateTimeImmutable(),
    )->withMention());

    $fake->assertSent('Hello, Jane!');
});
```

```php tab=PHPUnit
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

public function test_the_bot_replies_to_a_mention(): void
{
    $fake = Converse::fake();

    Converse::incoming('deploy', Message::make(
        new Thread('slack', 'C0123456789'),
        'Hello @deploy',
        new User('U0000001', name: 'Jane'),
        now()->toDateTimeImmutable(),
    )->withMention());

    $fake->assertSent('Hello, Jane!');
}
```

The bot receiving an incoming event must already listen on the event's connection. String assertions will pass when a recorded message contains the given string, while cards are matched using their fallback text. Attachments are matched using their caption or, when they have no caption, their file name. Ephemeral messages are recorded as sent messages. The fake provides a variety of assertions:

```php
use Laravel\Converse\Enums\Emoji;

// Assert a message was sent...
$fake->assertSent('Hello, Jane!');
$fake->assertSentCount(1);
$fake->assertNothingSent();

// Assert a message was edited or deleted...
$fake->assertEdited('approved');
$fake->assertDeleted();

// Assert a reaction was added or removed...
$fake->assertReactionAdded(Emoji::Eyes);
$fake->assertReactionRemoved(Emoji::Eyes);

// Assert an attachment or a direct message was sent...
$fake->assertAttachmentSent();
$fake->assertDirectMessageSent('slack', 'U0000001');

// Assert a typing indicator status was shown...
$fake->assertStatus('Searching the docs...');

// Assert a tool approval was requested or resolved...
$fake->assertApprovalRequested();
$fake->assertApprovalRequested('SendMessage');
$fake->assertApprovalResolved(approved: true);
```

Most assertions also have an opposite, such as `assertNotSent`, `assertNotEdited`, `assertNotDeleted`, `assertReactionNotAdded`, `assertAttachmentNotSent`, and `assertNoApprovalRequested`.

If you need to inspect a message more closely, you may pass a closure to the `assertSent`, `assertNotSent`, `assertEdited`, `assertNotEdited`, `assertAttachmentSent`, `assertAttachmentNotSent`, and `assertDirectMessageSent` assertions. The closure receives the message's content, which is a string, a `Markdown` instance, or a card, along with the thread it was sent to:

```php
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Thread;

$fake->assertSent(function (mixed $content, Thread $thread) {
    return $content instanceof Card && $thread->channel()->id() === 'C0123456789';
});
```

To test an agent bot without sending requests to your AI provider, you should [fake the agent](/docs/{{version}}/ai-sdk#testing-agents) before sending the event:

```php
use App\Ai\Agents\SupportAgent;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

SupportAgent::fake(['Hello, Jane!']);

$fake = Converse::fake();

Converse::incoming('support', Message::make(
    new Thread('slack', 'C0123456789'),
    'Hello @support',
    new User('U0000001', name: 'Jane'),
    now()->toDateTimeImmutable(),
)->withMention());

$fake->assertSent('Hello, Jane!');
```

To test a button click, send an `Action` event to a bot whose handler implements the `HandlesActions` contract, such as the `support` bot's `SupportBot` handler from the [combined agent and handler example](#combining-agents-and-handlers):

```php
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

Converse::incoming('support', new Action(
    new Thread('slack', 'C0123456789'),
    'approve-refund',
    new User('U0000001', name: 'Jane'),
    value: '1042',
    messageId: '1712345678.000100',
));

$fake->assertEdited('approved');
```

When an agent's tools look up users or download attachments, you may give the fake the data it should return using the `withUsers` and `withAttachmentContents` methods. In addition, the `withUsers` and `withChannels` methods provide the users and channels that the `@user` and `#channel` destinations of your [schedules](#scheduled-turns) resolve to:

```php
use Laravel\Converse\Channel;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\User;

$fake = Converse::fake()
    ->withUsers(new User('U0000001', name: 'Jane', username: 'jane'))
    ->withChannels(new Channel('C0123456789', '#support'))
    ->withAttachmentContents('F0000001', 'Invoice contents');
```

<a name="testing-web-chats"></a>
### Testing Web Chats

Since a [web chat](#web-chat) receives each message through an HTTP request, you may test a web chat by sending the message to the bot's `web` connection route as an authenticated user. Then, you may read the thread's messages from the `Converse::chat` method:

```php tab=Pest
use App\Ai\Agents\Assistant;
use App\Models\User;
use Laravel\Converse\Facades\Converse;

test('the assistant answers in the web chat', function () {
    Assistant::fake(['Hello, Jane!']);

    $this->actingAs(User::factory()->create());

    $this->postJson('/converse/assistant/web', [
        'messages' => [['id' => 'message-1', 'role' => 'user', 'content' => 'Hello']],
    ])->assertAccepted();

    $messages = collect(Converse::chat('assistant')->toArray()['messages']);

    expect($messages->firstWhere('role', 'assistant')['content'])->toBe('Hello, Jane!');
});
```

```php tab=PHPUnit
use App\Ai\Agents\Assistant;
use App\Models\User;
use Laravel\Converse\Facades\Converse;

public function test_the_assistant_answers_in_the_web_chat(): void
{
    Assistant::fake(['Hello, Jane!']);

    $this->actingAs(User::factory()->create());

    $this->postJson('/converse/assistant/web', [
        'messages' => [['id' => 'message-1', 'role' => 'user', 'content' => 'Hello']],
    ])->assertAccepted();

    $messages = collect(Converse::chat('assistant')->toArray()['messages']);

    $this->assertSame('Hello, Jane!', $messages->firstWhere('role', 'assistant')['content']);
}
```

When your tests use the `sync` queue driver, the turn will have finished by the time the request returns.