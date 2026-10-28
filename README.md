# Laravel Converse

- [Introduction](#introduction)
- [Installation](#installation)
- [Configuration](#configuration)
    - [Webhooks](#webhooks)
    - [Queues](#queues)
    - [Rate Limits](#rate-limits)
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
    - [Identifying Platform Users](#identifying-platform-users)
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
    - [Sending Files From the Browser](#sending-files-from-the-browser)
    - [Approving Tools in the Browser](#approving-tools-in-the-browser)
    - [Reacting to the Chat](#reacting-to-the-chat)
    - [Handling Errors](#handling-errors)
    - [Identifying Web Users](#identifying-web-users)
    - [Allowing Guests](#allowing-guests)
    - [Building Your Own Chat](#building-your-own-chat)
- [Custom Drivers](#custom-drivers)
- [Pruning Threads](#pruning-threads)
- [Testing](#testing)
    - [Testing Web Chats](#testing-web-chats)

<a name="introduction"></a>
## Introduction

[Laravel Converse](https://github.com/laravel/converse) provides a simple, unified API for building chat bots that communicate via Slack, Telegram, GitHub, and your own application's web pages. You write your bot once, and Converse will handle each platform's webhooks, threads, and message formats.

For example, you might build a support bot that answers questions in your team's Slack channels, replies to new GitHub issues, and chats with customers on your application's help page. Converse also integrates with the [Laravel AI SDK](/docs/{{version}}/ai-sdk), so an AI agent may answer your bot's messages while Converse manages the agent's conversation memory, typing indicators, [tools](#agent-tools), and [tool approvals](#tool-approvals).

New applications may start from [Agent Kit](/docs/{{version}}/agent-kit), which includes Converse and the AI SDK, already configured.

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

During installation, the command will first ask whether you plan to build a web chat. Answering yes registers the `assistant` bot on the `web` connection. In an Inertia application that uses Vue or React, the command also adds the chat page described in the [web chat documentation](#web-chat). Answering no leaves the `assistant` bot without connections until you add them to your `routes/bot.php` file. You may skip the web chat question by passing the `--without-web` option.

The `Assistant` agent uses the AI SDK's default provider, so you should add your provider's credentials, such as the `OPENAI_API_KEY` environment variable, as described in the [AI SDK documentation](/docs/{{version}}/ai-sdk#configuration).

> [!WARNING]
> Converse handles messages from chat platforms and the web chat on your queue, so your bots reply to those messages only while a [queue worker](/docs/{{version}}/queues#running-the-queue-worker) is running.

Once Converse is installed, you may chat with the `assistant` bot from your terminal by running `php artisan converse:chat assistant`. The [terminal chat documentation](#chatting-from-the-terminal) covers the command in detail.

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

    'web' => [
        'driver' => 'web',
        // ...
    ],
],
```

Since each connection represents a single account, you may define several connections that use the same driver, such as two Slack connections for two different Slack workspaces. The `web` connection's options are covered in the [web chat documentation](#web-chat).

<a name="webhooks"></a>
### Webhooks

Each bot receives webhooks for each of its connections at the following URL:

```text
{APP_URL}/converse/{bot}/{connection}
```

For example, a bot named `support` will receive Slack webhooks at `/converse/support/slack`. Converse will verify and acknowledge each webhook immediately, then handle it on your queue.

A bot receives webhooks only for the connections it was [registered](#defining-bots) with in your `routes/bot.php` file. Converse will respond to any other webhook, including a platform's verification request, with a `404` status code. Therefore, you should register the bot on the platform's connection before configuring the platform.

<a name="queues"></a>
### Queues

By default, Converse uses your application's default queue connection and queue name. You may use another queue connection or queue name by setting the `CONVERSE_QUEUE_CONNECTION` and `CONVERSE_QUEUE_NAME` environment variables:

```ini
CONVERSE_QUEUE_CONNECTION=redis
CONVERSE_QUEUE_NAME=converse
```

By default, Converse's queued jobs, which answer your bots' messages, will time out after 60 seconds. You may give your agents more time to answer, such as when they invoke several slow tools, by increasing the `CONVERSE_PROCESSING_TIMEOUT` environment variable. Both the `CONVERSE_PROCESSING_LOCK_TTL` value and your queue connection's [`retry_after`](/docs/{{version}}/queues#job-expiration) value should remain greater than the timeout:

```ini
CONVERSE_PROCESSING_TIMEOUT=180
CONVERSE_PROCESSING_LOCK_TTL=210
```

Web chats use the `web` connection's `run_timeout` option instead, as described in the [web chat documentation](#running-web-turns).

<a name="rate-limits"></a>
### Rate Limits

Converse waits as long as Slack, Telegram, or GitHub asks before retrying a rate limited request. For a short wait, Converse pauses the job and then sends the same request again. By default, waits of up to 5 seconds count as short. You may change this limit using the `CONVERSE_PROCESSING_RATE_LIMIT_WAIT` environment variable:

```ini
CONVERSE_PROCESSING_RATE_LIMIT_WAIT=10
```

For a longer wait, Converse releases the job back onto your [queue](#queues), so the job runs again once the wait has passed. Actions, reactions, and commands go back onto the queue in the same way. By default, each job gets up to 3 attempts, and you may change this number using the `CONVERSE_PROCESSING_MAX_ATTEMPTS` environment variable. Once the attempts run out, Converse drops the turn without sending the usual failure message. However, the `sync`, `deferred`, and `background` queue connections cannot delay a job, so a rate limited job on these connections fails immediately, and the turn's messages are handled again along with the next message.

A handler runs again from the start, so it will send anything it sent before the rate limit a second time. For an agent bot, Converse keeps the agent's finished reply and sends it on the next attempt without prompting the agent again, unless a new message joined the turn in the meantime.

Outside of a turn, such as in your own jobs, a rate limited request will throw a `RateLimitedException`. The exception's `retryAfter` method returns the number of seconds to wait:

```php
use Laravel\Converse\Exceptions\RateLimitedException;

try {
    $thread->send('Your deployment finished.');
} catch (RateLimitedException $exception) {
    $this->release($exception->retryAfter());
}
```

<a name="database-and-cache"></a>
### Database and Cache

Converse stores threads and their messages using your application's default database connection. In addition, Converse uses your application's default cache store to coordinate your bots' replies, such as by locking each thread while the bot is answering it. Therefore, the cache store must support [atomic locks](/docs/{{version}}/cache#atomic-locks), and queue workers running on more than one server should all use the same cache store. You may use another database connection or cache store by setting the `CONVERSE_DB_CONNECTION` and `CONVERSE_CACHE_STORE` environment variables:

```ini
CONVERSE_DB_CONNECTION=pgsql
CONVERSE_CACHE_STORE=redis
```

<a name="platforms"></a>
## Platforms

Converse includes drivers for Slack, Telegram, and GitHub. Each platform requires its own credentials and delivers webhooks to a public HTTPS URL, such as your [Laravel Cloud](https://cloud.laravel.com) URL or a tunnel from [Laravel Herd](https://herd.laravel.com), [Expose](https://expose.dev), or [Ngrok](https://ngrok.com/).

The `converse:setup` Artisan command connects each platform and writes its credentials to your local `.env` file. If the URL serves a deployed copy of your application, you should add the same variables to that environment. You may run the command again whenever the URL changes, and pass the `--bot` option when several bots share a connection.

<a name="slack"></a>
### Slack

The quickest way to connect a Slack bot is the `converse:setup` Artisan command. Before running it, you should [register your bot on the `slack` connection](#webhooks):

```shell
php artisan converse:setup slack
```

The command creates the Slack App using an app configuration token, which you may generate under **Your App Configuration Tokens** at [api.slack.com/apps](https://api.slack.com/apps). Converse does not save this token. Once you install the app and paste its bot token, the command writes `SLACK_BOT_TOKEN` and `SLACK_WEBHOOK_SECRET` to your `.env` file and points the app at your bot's webhook URL, which Slack verifies immediately.

<a name="configuring-slack-manually"></a>
#### Configuring Slack Manually

Alternatively, you may create the Slack App yourself. Slack sends a verification request to your webhook URL when you create a Slack App. Therefore, before creating the app, your application should be available at a public HTTPS URL, with your bot [registered on the `slack` connection](#webhooks). While developing, you may expose your local application using a tunnel such as [Cloudflare Tunnel](https://developers.cloudflare.com/tunnel/), [Expose](https://expose.dev), or [Ngrok](https://ngrok.com/).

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

Once the Slack App has been created, Slack will warn you that the request URL is not verified. This warning is expected, since Converse rejects Slack's verification request until you add the Slack App's signing secret to your application.

Next, install the Slack App in your workspace. Copy the "Bot User OAuth Token" from the **Install App** page and the "Signing Secret" from the **Basic Information** page, and add both values to your application's environment variables:

```ini
SLACK_BOT_TOKEN=xoxb-your-bot-token
SLACK_WEBHOOK_SECRET=your-signing-secret
```

Once you have redeployed your application, click **Click here to verify** in the warning on the **App Manifest** page. Slack will send the verification request again, and Converse will answer it.

Finally, invite the bot to each channel it should read by sending `/invite @support` in the channel. The bot receives direct messages without an invitation. You should reinstall the Slack App in your workspace whenever you change its scopes.

Your bot answers the manifest's `/support` slash command only when its [handler](#creating-handlers) implements the `HandlesCommands` contract, since agent bots do not answer slash commands. Otherwise, you may remove the `slash_commands` entry from the manifest.

<a name="telegram"></a>
### Telegram

The quickest way to connect a Telegram bot is the `converse:setup` Artisan command. Before running it, you should [register your bot on the `telegram` connection](#webhooks):

```shell
php artisan converse:setup telegram
```

The command walks you through creating the bot with [@BotFather](https://t.me/botfather), writes `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME`, and `TELEGRAM_WEBHOOK_SECRET` to your `.env` file, and registers your bot's webhook URL with Telegram.

<a name="configuring-telegram-manually"></a>
#### Configuring Telegram Manually

Alternatively, you may configure the bot yourself. To create a Telegram bot, send `/newbot` to [@BotFather](https://t.me/botfather). Then, add the bot's token, its username without the `@`, and a random webhook secret to your application's `.env` file. Telegram accepts letters, numbers, underscores, and hyphens in the secret:

```ini
TELEGRAM_BOT_TOKEN=123456789:your-bot-token
TELEGRAM_BOT_USERNAME=support_bot
TELEGRAM_WEBHOOK_SECRET=your-random-secret
```

Next, register the bot's webhook URL and secret with Telegram, replacing the token, the URL, and the secret with your own values:

```shell
curl -X POST "https://api.telegram.org/bot<your-bot-token>/setWebhook" \
    -d "url=https://example.com/converse/support/telegram" \
    -d "secret_token=<your-webhook-secret>" \
    -d "allowed_updates=[\"message\",\"edited_message\",\"channel_post\",\"edited_channel_post\",\"callback_query\",\"message_reaction\"]"
```

By default, Telegram's privacy mode limits a bot to the group messages meant for it, such as commands and replies to the bot's messages. To receive every group message, send `/setprivacy` to BotFather, choose "Disable", and then remove the bot from each group and add it back. In addition, Telegram sends reaction events only to bots that are group administrators.

On Telegram, each chat is a channel. In a group with topics enabled, each topic is a thread. Otherwise, the whole chat is a single thread.

<a name="github"></a>
### GitHub

On GitHub, the repository is the channel, each issue or pull request is a thread, and each comment is a message. Your bot posts comments as a GitHub App.

The quickest way to connect a GitHub bot is the `converse:setup` Artisan command. Before running it, you should [register your bot on the `github` connection](#webhooks):

```shell
php artisan converse:setup github
```

The command links to a page that creates a GitHub App for your account or organization with the permissions, events, and webhook URL your bot needs. Once you confirm on GitHub, the command writes `GITHUB_APP_ID`, `GITHUB_PRIVATE_KEY`, and `GITHUB_WEBHOOK_SECRET` to your `.env` file and links to the app's install page.

<a name="configuring-github-manually"></a>
#### Configuring GitHub Manually

Alternatively, you may create the GitHub App yourself. To create the GitHub App, open **Settings > Developer settings > GitHub Apps** for your user or organization and click **New GitHub App**. Then, configure the app with the following settings:

<div class="content-list" markdown="1">

- **Webhook URL**: Your bot's [webhook URL](#webhooks), such as `https://example.com/converse/support/github`.
- **Webhook secret**: A random string, which Converse uses to verify each webhook.
- **Repository permissions**: "Read and write" for **Issues** and **Pull requests**, and "Read-only" for **Metadata**.
- **Subscribe to events**: **Issues**, **Issue comment**, **Pull request**, and **Pull request review comment**.
- **Where can this GitHub App be installed?**: "Any account" if the app should serve accounts other than your own.

</div>

Once the app has been created, copy its "App ID" and click **Generate a private key**. Then, install the app on the repositories your bot serves, and add the App ID, the private key, and the webhook secret to your application's `.env` file. You should wrap the key in double quotes so that the value may span several lines. Alternatively, you may set the variable to a `file://` URL that points to the key file:

```ini
GITHUB_APP_ID=123456
GITHUB_WEBHOOK_SECRET=your-random-secret
GITHUB_PRIVATE_KEY="-----BEGIN RSA PRIVATE KEY-----
MIIEpAIBAAKCAQEA...
-----END RSA PRIVATE KEY-----"

# Or...
GITHUB_PRIVATE_KEY=file:///path/to/your-app.private-key.pem
```

For repositories hosted on GitHub Enterprise Server, you may set the `GITHUB_API_URL` environment variable to your instance's API URL:

```ini
GITHUB_API_URL=https://github.example.com/api/v3
```

<a name="github-platform-differences"></a>
#### GitHub Platform Differences

The body of an issue or pull request is the first message in its thread. Comments on the "Files changed" tab of a pull request form their own threads, so your bot's reply will appear under the review comment it answers. Converse treats both `@{slug}` and `@{slug}[bot]` as mentions of your bot, where `{slug}` is your GitHub App's slug.

GitHub renders comments as GitHub Flavored Markdown. Converse posts a plain string as literal text, so Markdown characters will be escaped and `@` handles will not notify anyone. To format a comment or mention a user, you should send a [`Markdown` instance](#sending-messages). [Cards](#cards) are also rendered as Markdown. Link buttons become links, and other controls become bold labels.

Since GitHub does not offer buttons, [tool approval](#tool-approvals) requests ask the user to reply with a word such as `approve` or `reject`. The reply may mention the bot, such as `@support approve`.

On GitHub, the `id` method of an event's [user](#bot-events) returns the user's login, such as `taylorotwell`, since GitHub identifies the author of a comment by login.

Your bot may add and remove the eight reactions GitHub offers, which correspond to the following `Emoji` enum cases: `ThumbsUp`, `ThumbsDown`, `Laugh`, `Thinking`, `Heart`, `Party`, `Rocket`, and `Eyes`. However, GitHub does not send reaction events to your bot. In addition, your bot may edit the body of an issue or pull request, but it may not delete it. The [capabilities](#capabilities) table lists the other features GitHub does not support.

<a name="defining-bots"></a>
## Defining Bots

Bots are registered in your application's `routes/bot.php` file using the `Converse` facade. The `converse:install` command has already registered the `assistant` bot in this file:

```php
use App\Ai\Agents\Assistant;
use Laravel\Converse\Facades\Converse;

Converse::agent('assistant', Assistant::class)
    ->connections([
        'web',
        // 'slack',
        // 'telegram',
    ]);
```

Each bot has a name, the [connections](#configuration) it listens on, and either an AI agent or a handler that answers its messages:

<div class="content-list" markdown="1">

- An **agent bot** answers messages using an [AI agent](#ai-agents) and is registered using the `agent` method, like the `assistant` bot. Agent bots are ideal for open-ended conversations, such as answering support questions.
- A **handler bot** answers messages using a [handler](#handlers), a class you write, and is registered using the `bot` method. Handler bots are ideal for predictable tasks, such as running a deployment when a user types `/deploy`.

</div>

An agent bot may also let a handler receive some events, such as slash commands. The [combining agents and handlers](#combining-agents-and-handlers) documentation explains how.

You may generate an agent using the `make:bot` Artisan command with the `--agent` option, or a handler using the same command without it. The [agent bots](#agent-bots) and [creating handlers](#creating-handlers) documentation covers each in detail. Next, register each class as a bot. The `connection` method accepts one or more connection names, while the `connections` method accepts an array:

```php
use App\Ai\Agents\SupportAgent;
use App\Bots\DeployBot;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->connection('slack', 'telegram');

Converse::bot('deploy', DeployBot::class)
    ->connection('slack');
```

Each time a bot answers the new messages in a thread is known as a "turn". Converse will run only one turn per thread at a time.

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

Each line you type reaches the bot as a direct message. A handler that implements `HandlesMentions` but neither `HandlesDirectMessages` nor `HandlesMessages` will receive these messages in its `handleMention` method, so the handler generated by the `make:bot` command answers them as well.

A line that starts with `/` reaches the bot as a slash command, except for the chat's own commands, which you may list by typing `/help`. To leave the chat, type `exit` or press the escape key. The command will then display the conversation's ID, which you may pass to the `--thread` option to resume the conversation later.

You may omit the bot's name when your application registers only one bot. In addition, you may pass a message as the second argument. The command will send the message, display the bot's reply, and exit:

```shell
php artisan converse:chat support "Where is my order?"
```

<a name="debouncing-messages"></a>
### Debouncing Messages

Users often send several short messages one after another. The `debounce` method makes your bot wait a number of seconds after a message arrives before starting a turn, so that the turn includes the messages sent in the meantime:

```php
use App\Ai\Agents\SupportAgent;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->connection('slack')
    ->debounce(3);
```

To debounce every bot, you may set the `CONVERSE_PROCESSING_DEBOUNCE` environment variable to the number of seconds instead.

<a name="middleware"></a>
### Middleware

Middleware may inspect, change, or drop a bot event before your bot receives it. To create a new middleware, use the `make:bot-middleware` Artisan command. The new middleware will be placed in your application's `app/Bots/Middleware` directory:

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

For example, to make a bot answer only direct messages, you may pass a closure that drops every other event:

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

Converse [batches](#batched-messages) the messages that arrive during a turn into the next turn. Your middleware will receive only the newest message of the batch, while an agent receives every message.

Middleware also runs for [scheduled](#scheduled-turns) and [prompted](#prompting-agents) turns, whose user is anonymous, so the `EnsureUserIsEmployee` middleware above would drop them. You may detect these turns using the message's `isScheduled` method.

<a name="ai-agents"></a>
## AI Agents

Any agent written with the [Laravel AI SDK](/docs/{{version}}/ai-sdk) may answer a bot's messages. Converse includes the AI SDK as a dependency, and the `converse:install` command publishes the migrations that agents need to remember their conversations.

<a name="agent-bots"></a>
### Agent Bots

An agent that answers a bot's messages should use the AI SDK's [`RemembersConversations`](/docs/{{version}}/ai-sdk#remembering-conversations) trait, so that the agent remembers each thread's earlier messages. The `make:bot` command's `--agent` option creates an agent that already uses the trait. You may also create an agent using the AI SDK's `make:agent` Artisan command and add the trait yourself:

```shell
php artisan make:bot SupportAgent --agent
```

Once registered as a bot using the `agent` method, the agent will answer mentions, direct messages, and messages in subscribed threads. Converse will show a typing indicator while the agent works. Unlike a handler bot, an agent bot does not wait for the current turn to finish. A message that arrives while the agent is answering stops the turn, and Converse starts a new one with every waiting message. However, stopping a turn will not undo the work of any tool the agent has already invoked.

On Slack, Telegram, and the `converse:chat` command, agent bots do not answer slash commands. To respond to slash commands, you may [combine the agent with a handler](#combining-agents-and-handlers) that implements the `HandlesCommands` contract. On the `web` connection, a message that starts with `/` is treated as a slash command only when the bot's handler implements `HandlesCommands`. Otherwise, the message reaches the agent as an ordinary message.

By default, an agent bot subscribes to each thread it is mentioned in, so follow-up messages do not need another mention. You may disable this behavior by invoking the `unsubscribeFromMentions` method:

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

On the [`web` connection](#web-chat), the closure may also receive the user the chat belongs to by declaring a `$participant` argument. Typically, this is your application's authenticated user, so you may pass the user to your agent and its tools, such as to return only the user's own records:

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

Converse registers only the tools that the current thread may use. For example, the reaction tools are registered only when the platform supports [reactions](#capabilities), and agents do not receive the `ListUsers`, `GetChannel`, `Subscribe`, or `Unsubscribe` tools in direct messages. Since a web chat has a single user and no channel, agents on the `web` connection do not receive any of the default tools.

You may remove some of the default tools from an agent bot using the `withoutTools` method:

```php
use App\Ai\Agents\SupportAgent;
use Laravel\Converse\Ai\Tools\Subscribe;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->connection('slack')
    ->withoutTools([Subscribe::class]);
```

The `messaging` and `cards` groups are disabled by default. To give them to your agent, return them from the agent's `tools` method. The object returned by the `Converse::tools` method provides a method for each group:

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

The card tools allow the agent to send [cards](#cards) with buttons. A click on one of these buttons will reach the agent as a new turn. You may handle these clicks using your own code instead by [combining the agent with a handler](#combining-agents-and-handlers) that implements the [`HandlesActions`](#handling-button-clicks) contract. Converse will continue to handle tool approval buttons.

On Slack, you may also return the `SendEphemeralMessage` tool from your agent's `tools` method, which sends a message that only the user who started the turn may see. Unlike the grouped tools, the tool [requires approval](#tool-approvals) by default. To let the agent send ephemeral messages without asking, you may invoke the tool's `withoutApproval` method:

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

Your agent's own [tools](/docs/{{version}}/ai-sdk#tools) are provided alongside Converse's tools. You may register one of these tools conditionally by defining a `shouldRegister` method on the tool. The method receives the current thread, and Converse will provide the tool to the agent only when the method returns `true`. Any other dependencies type-hinted on the method will be injected by the [service container](/docs/{{version}}/container):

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

Converse invokes the `shouldRegister` method only while a bot is answering a thread. Prompting the agent yourself, such as by invoking `(new SupportAgent)->prompt('...')`, always registers the tool. However, the groups returned by `Converse::tools` will be empty, since their tools require a thread.

<a name="using-the-current-thread-in-tools"></a>
#### Using the Current Thread in Tools

Your own tools may also interact with the current thread, such as by sending a card. You may access the thread by resolving the `Laravel\Converse\ThreadContext` class from the [service container](/docs/{{version}}/container) and invoking its `thread` method. The `thread` method will return `null` when you prompt the agent yourself instead of through a bot:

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

Converse will pause the turn and send the user a card with **Approve** and **Reject** buttons whenever an agent bot invokes a tool that [requires approval](/docs/{{version}}/ai-sdk#human-tool-approval). Once the user decides, Converse will resume the turn. Your own tools that require approval work this way without any additional configuration.

> [!NOTE]
> Tool approvals require an agent that uses the `RemembersConversations` trait.

The tools in Converse's groups do not require approval by default. You may require approval for some of them by passing their class names to the group's `requireApproval` method:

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

Invoking the `requireApproval` method without arguments requires approval for every tool in the group that supports it. The `threadContext` tools and the `UpdateStatus` tool never require approval.

Only the user whose message started the turn may answer the request. On [scheduled](#scheduled-turns) and [prompted](#prompting-agents) turns, which no user started, any user in the thread may answer it.

Users may answer by clicking a button or by replying with a single word, such as `yes` or `approve` to approve the request, or `no` or `reject` to reject it. On platforms without buttons, such as [GitHub](#github-platform-differences), replying is the only option.

The approval card displays each of the tool's arguments in full. Converse does not run a tool whose arguments are too large for the platform to display. Instead, Converse tells the user in the thread that the request was too large to review.

On chat platforms, a pending approval will expire after one hour by default. You may change this duration, in seconds, using the `CONVERSE_PROCESSING_APPROVAL_TTL` environment variable:

```ini
CONVERSE_PROCESSING_APPROVAL_TTL=7200
```

On chat platforms, Converse dispatches the `ApprovalRequested` and `ApprovalResolved` [events](/docs/{{version}}/events) as approvals are requested and resolved. You may listen for these events to record each decision. Typically, these listeners should be registered in the `boot` method of your application's `AppServiceProvider`:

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

On the `web` connection, the browser displays and answers approval requests instead, and Converse dispatches the `WebApprovalRequested` and `WebApprovalResolved` events, as described in the [web chat documentation](#approving-tools-in-the-browser).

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

The optional second argument names the schedule, which you may pass to the `converse:schedule:run` command. The name defaults to the bot's name, so a bot with several schedules should name each one.

The `in` method accepts a channel ID or name, such as `#general`. On Slack, it also accepts a username, such as `@taylor`, to send a direct message. You may invoke the `in` method several times to send the turn to several destinations, but only after the bot's `connection` method.

The agent may decide that a turn has nothing to report, such as when asked to "post any failed deployments" and none failed. In that case, Converse sends no message. Users may reply in the thread of a scheduled turn without mentioning the bot.

Schedules use your application's timezone by default. You may change the timezone of every schedule using the `CONVERSE_SCHEDULES_TIMEZONE` environment variable, or chain the `timezone` method onto a single schedule:

```php
->weekdays()
->dailyAt('09:00')
->timezone('Europe/Lisbon');
```

You may disable every schedule, such as on your local machine, by setting the `CONVERSE_SCHEDULES_ENABLED` environment variable to `false`.

> [!NOTE]
> Scheduled turns require a running [scheduler](/docs/{{version}}/scheduling#running-the-scheduler) and queue worker.

You may list your bots' schedules using the `converse:schedule:list` Artisan command. In addition, you may dispatch a schedule to your queue immediately by passing the bot's name and the schedule's name to the `converse:schedule:run` Artisan command:

```shell
php artisan converse:schedule:list

php artisan converse:schedule:run support daily-summary
```

<a name="prompting-agents"></a>
### Prompting Agents

Sometimes you may wish to start a turn when something happens in your application, such as from an event listener or a queued job. To accomplish this, you may invoke the `prompt` method on a thread retrieved from the agent bot. Like scheduled turns, the turn will run on your queue:

```php
use Laravel\Converse\Facades\Converse;

Converse::bot('support')
    ->thread('slack', '#deployments')
    ->prompt("Deployment {$deployment->id} failed. Find out why and tell the team.");
```

You may also pass a `key` argument to the `prompt` method. Converse will ignore any later prompt with the same key in the same thread, so that a retried job does not start the turn twice:

```php
->prompt('Summarize the incident.', key: "incident-{$incident->id}");
```

A prompted turn will wait for any turn already running in the thread to finish instead of stopping it. As with scheduled turns, Converse will not send a message when the agent decides that there is nothing to report.

<a name="handlers"></a>
## Handlers

Handler bots answer messages using your own code instead of an AI agent. For example, a handler bot might run a deployment when a user types `/deploy`, or post a card when a new order needs review.

<a name="creating-handlers"></a>
### Creating Handlers

To create a new handler, use the `make:bot` Artisan command. The new handler will be placed in your application's `app/Bots` directory:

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

Converse will invoke only the first matching method in the table above, even when a message matches more than one contract. Converse will ignore any events triggered by your bot itself.

The handler generated by the `make:bot` command implements only `HandlesMentions`. [In your terminal](#chatting-from-the-terminal) and the [web chat](#web-chat), where every message is a direct message, Converse sends these messages to its `handleMention` method.

<a name="bot-events"></a>
### Bot Events

Each handler method receives a bot event from the `Laravel\Converse\BotEvents` namespace, such as the `Message` event received by the `handleMention` method [above](#creating-handlers). Each bot event's `thread` method returns the event's [thread](#threads):

<div class="overflow-auto">

| Event | Methods |
| --- | --- |
| `Message` | `id`, `text`, `user`, `sentAt`, `isMention`, `isDirectMessage`, `isEdited`, `isScheduled`, `attachments`, `batch`, `others`, `addReaction`, `removeReaction` |
| `Command` | `name`, `text`, `user` |
| `Action` | `actionId`, `value`, `messageId`, `user` |
| `Reaction` | `emoji`, `is`, `isAdded`, `messageId`, `user` |
| `MessageUpdated` | `message` |
| `MessageDeleted` | `messageId`, `deletedAt` |

</div>

The `user` method of an event returns a `Laravel\Converse\User` instance, which provides the `id`, `name`, `username`, `isBot`, and `isAnonymous` methods. The `name` and `username` methods return `null` when the platform does not provide the value, while the `isAnonymous` method returns `true` for the user of a scheduled turn or a guest.

The `name` method of a `Command` event returns the command's name without its leading slash:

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

<a name="identifying-platform-users"></a>
### Identifying Platform Users

Each platform identifies a user by its own ID, such as `U0123456789` on Slack or a login on GitHub, so the same person has a different ID on each platform. To recognize the person as one of your application's users, you may store each platform ID in a model that belongs to the user, such as a `ConnectedAccount` model, and look it up using the event's connection and user:

```php
use Laravel\Converse\Contracts\BotEvent;

/**
 * Find the user who sent the given bot event.
 */
public static function userFor(BotEvent $event): ?User
{
    if ($event->user()->isAnonymous()) {
        return null;
    }

    return static::query()
        ->where('connection', $event->thread()->connection())
        ->where('platform_user_id', $event->user()->id())
        ->first()
        ?->user;
}
```

A [middleware](#middleware) may then drop the events of people your application does not know yet, and send them a link to sign in. Since a [`LinkButton`](#link-buttons) opens a URL without reaching your bot, a signed URL that carries the connection and the platform ID allows the signed-in user to claim the platform account:

```php
use Illuminate\Support\Facades\URL;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\LinkButton;

$url = URL::temporarySignedRoute('accounts.connect', now()->addMinutes(30), [
    'connection' => $event->thread()->connection(),
    'id' => $event->user()->id(),
]);

$event->thread()->sendEphemeral(
    Card::make('Connect your account')
        ->withChildren(Actions::make(LinkButton::make('Sign in', $url)))
        ->withFallback("Sign in to connect your account: {$url}"),
    $event->user(),
);
```

An agent bot's closure may receive both the web chat's [`$participant`](#agent-bots) and the newest `$message`, so a single bot may resolve its user on every connection:

```php
use App\Ai\Agents\SupportAgent;
use App\Models\ConnectedAccount;
use App\Models\User;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', fn (?User $participant, BotEvent $message) => new SupportAgent(
    $participant ?? ConnectedAccount::userFor($message),
))->connection('web', 'slack', 'telegram');
```

<a name="subscriptions"></a>
### Subscriptions

You may invoke the thread's `subscribe` method so that your handler receives every later message in the thread without another mention. Converse will then send each new message in the thread to your handler's `handleSubscribedMessage` method:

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

Messages that arrive during a handler bot's turn, or while the bot is [debouncing](#debouncing-messages), will be held until the next turn, and your handler will receive the newest of them. To read every message in the turn, oldest first, you may use the message's `batch` method:

```php
foreach ($message->batch() as $turnMessage) {
    // ...
}
```

The `others` method returns the same messages without the newest one.

<a name="combining-agents-and-handlers"></a>
### Combining Agents and Handlers

You may pass a handler to an agent bot's `handler` method so that your own code handles some of the bot's events, such as slash commands:

```php
use App\Ai\Agents\SupportAgent;
use App\Bots\SupportBot;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->handler(SupportBot::class)
    ->connection('slack');
```

The handler will receive each type of bot event covered by the contracts it implements. The agent will receive the remaining mentions, direct messages, messages in subscribed threads and in threads the bot started, button clicks, and [scheduled](#scheduled-turns) and [prompted](#prompting-agents) turns. The `HandlesFallback` contract's `handleFallback` method will receive only the events that the agent does not handle.

However, the `HandlesMessages` contract receives every message that the handler's other methods do not, including mentions and direct messages. Therefore, once the handler implements `HandlesMessages`, the agent will answer only button clicks and scheduled and prompted turns.

<a name="threads"></a>
## Threads

A `Laravel\Converse\Thread` instance represents one thread on a platform, such as a Slack thread or a GitHub issue. Within a tool, you may access the current thread using the [thread context](#using-the-current-thread-in-tools).

To post outside of a turn, such as from a queued job, you may retrieve a thread using the bot's `thread` method. The `thread` method accepts a connection name, a channel ID or name, and an optional thread ID. Without a thread ID, messages will be posted to the channel itself, which GitHub does not support:

```php
use Laravel\Converse\Facades\Converse;

$channel = Converse::bot('support')->thread('slack', '#support');

$thread = Converse::bot('support')->thread('slack', '#support', '1712345678.000100');

$issue = Converse::bot('support')->thread('github', 'laravel/converse', '42');
```

The `bot` method returns any registered bot, whether it is an agent bot or a handler bot. Like the `in` method of a [schedule](#scheduled-turns), the `thread` method will resolve a channel name such as `#support` to its ID.

To reply to a thread later, such as when a long-running job finishes, you may store the thread's `connection`, `channel()->id()`, and `id` values, then pass them back to the `thread` method:

```php
$order->update([
    'chat_connection' => $thread->connection(),
    'chat_channel' => $thread->channel()->id(),
    'chat_thread' => $thread->id(),
]);

Converse::bot('support')
    ->thread($order->chat_connection, $order->chat_channel, $order->chat_thread)
    ->send('Your order has shipped.');
```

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

The `sendEphemeral` method sends a message that is visible only to the user who triggered the event. On platforms without ephemeral messages, Converse will send the user a direct message instead. Outside of a turn, you should pass the recipient as the second argument:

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

You may also pass a message's ID, such as the `messageId` of an `Action` or `Reaction` event, to the thread's `edit`, `delete`, `addReaction`, and `removeReaction` methods:

```php
$thread->edit($messageId, 'All done!');

$thread->addReaction($messageId, Emoji::ThumbsUp);
```

In addition to an `Emoji` case, reactions accept an emoji character or a shortcode, such as `'👀'` or `'eyes'`. However, each platform limits the reactions your bot may use. The `ThumbsUp`, `ThumbsDown`, `Heart`, `Party`, and `Eyes` cases work on Slack, Telegram, and GitHub.

> [!NOTE]
> Telegram allows one reaction per message from your bot, so a new reaction will replace the previous one.

<a name="typing-indicators"></a>
### Typing Indicators

The `updateStatus` method shows the platform's typing indicator, while the `clearStatus` method hides it. Slack and the `converse:chat` command will also display the status text you provide, or "is thinking..." when you do not provide any text. However, Slack displays statuses only inside a thread, and Telegram ignores the text. On platforms without typing indicators, such as GitHub, both methods will have no effect:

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

To post in the channel instead of the thread, you may use the `forChannel` method, which returns a thread for the channel that contains the current thread. Since GitHub comments always belong to an issue or pull request, channel threads are not available on GitHub:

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

On Telegram, your bot may send a direct message only to a user who has already started a chat with the bot.

<a name="capabilities"></a>
### Capabilities

Each platform supports a different set of features. Converse will throw an `UnsupportedCapabilityException` when you edit, delete, react, send an attachment, send an ephemeral message, or send a direct message on a platform that does not support the feature. You may check for support beforehand using the `supports` method and the `Capability` enum:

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

Cards are structured messages that each driver renders in the platform's own format. Slack receives Block Kit blocks, Telegram receives a formatted message with an inline keyboard, and GitHub receives GitHub Flavored Markdown. On the `web` connection, cards display only their fallback text, so their buttons and menus are not shown:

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

Slack displays the fallback text in notifications, while the other platforms display it when the card has no visible content. Without fallback text, Converse will use the card's title. The `Laravel\Converse\Cards` namespace contains the following elements:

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

Converse will invoke your handler's `handleAction` method with an `Action` event whenever a user clicks a `Button`. Your handler should implement the `HandlesActions` contract. The event's `actionId` method returns the button's ID, while its `value` method returns the button's value. Typically, you should edit the card once the click has been handled, such as by removing its buttons:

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

To send a click to another application instead of your handler, you may use the `withCallbackUrl` method. Converse will post each click to the given HTTPS URL from a queued job. The URL must resolve to a public IP address. To deliver only the first click, you may invoke the `once` method:

```php
use Laravel\Converse\Cards\Button;

Button::make('approve-refund')
    ->withLabel('Approve')
    ->withCallbackUrl('https://example.com/webhooks/refunds')
    ->once();
```

Each request contains a JSON body with the `type`, `actionId`, `value`, `user`, `threadId`, `messageId`, and `deliveryId` fields. The `deliveryId` value, which is also sent in the `Converse-Delivery` header, stays the same when a failed delivery is retried, so you may use it to ignore duplicate deliveries.

Converse stores each callback button in your cache for 30 days. After the first click on a `once` button, or after the button expires, a click will reach your bot as an ordinary `Action` event. Therefore, your `handleAction` method should ignore the actions it does not recognize.

Converse signs each request using the `CONVERSE_CALLBACKS_SIGNING_SECRET` environment variable, which must be set to a dedicated random value. Without this secret, sending a card with a callback button will throw an `InvalidActionCallbackException`. If the receiving application also uses Converse, you may verify each request by attaching the `converse.signed` middleware to the route. The middleware responds with a `403` status code when the signature is invalid, the request timestamp is more than five minutes from the current time, or the request repeats a nonce it has already accepted. You should define the route in your `routes/api.php` file, or exempt it from CSRF verification, because Converse does not send a CSRF token:

```php
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/refunds', function () {
    // ...
})->middleware('converse.signed');
```

You may change the number of seconds a request remains valid by passing it as a middleware parameter:

```php
->middleware('converse.signed:60');
```

If the receiving application does not use Converse, store the same secret, such as in a `services.converse.signing_secret` configuration value, and verify each request's `Converse-Signature` header yourself. The header contains `v1=` followed by an HMAC SHA-256 signature of the `Converse-Timestamp` header, the `Converse-Nonce` header, and the raw request body, joined by periods. You should also reject requests whose `Converse-Timestamp` header is too old:

```php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/refunds', function (Request $request) {
    $payload = $request->header('Converse-Timestamp').'.'.$request->header('Converse-Nonce').'.'.$request->getContent();

    $signature = 'v1='.hash_hmac('sha256', $payload, config('services.converse.signing_secret'));

    abort_unless(hash_equals($signature, (string) $request->header('Converse-Signature')), 403);
    abort_unless(abs(time() - (int) $request->header('Converse-Timestamp')) <= 300, 403);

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

To open a URL from a button, you may use a `LinkButton`. Unlike a `Button`, a `LinkButton` does not send an `Action` event to your bot:

```php
use Laravel\Converse\Cards\LinkButton;

LinkButton::make('View the order', 'https://example.com/orders/1042');
```

<a name="raw-platform-payloads"></a>
### Raw Platform Payloads

To send a platform's own message format instead of the rendered card, you may pass the driver's name and the raw payload to the `withRaw` method. Other platforms will continue to render the card:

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

By default, Converse stores up to 5 files per message, each up to 10 MB, and allows only images, PDF files, plain text files, and CSV files. Converse checks each file's MIME type against the file's contents. You may change these limits using the `attachments` options in your application's `config/converse.php` configuration file, where the allowed MIME types may contain wildcards such as `image/*`. The same limits apply to files sent to a bot's [`web` connection](#web-chat), which rejects a message that exceeds them with a `422` status code.

Converse will not store files that fail these checks. You may retrieve the skipped files using the message's `unavailableAttachments` method, and the reason each file was skipped using its `unavailable` method:

```php
foreach ($message->unavailableAttachments() as $attachment) {
    $message->thread()->send(
        "I skipped {$attachment->name()}: {$attachment->unavailable()}."
    );
}
```

Since GitHub does not send attachments to your bot, the `attachments` method always returns an empty collection on GitHub.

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

The `converse:install` command scaffolds the chat for you when you answer yes to its web chat question. The command registers the `assistant` bot on the `web` connection, publishes a chat page along with the components it renders, adds the `/chat` routes, and offers to install and build the frontend package using your application's package manager.

The chat page is published to `resources/js/pages`, and its components to `resources/js/components/converse`, where you may customize them like any other component in your application. The command never overwrites a file you have already published unless you pass the `--force` option.

<a name="rendering-the-chat"></a>
### Rendering the Chat

To set up the chat yourself, first add the `web` connection to your bot:

```php
use App\Ai\Agents\Assistant;
use Laravel\Converse\Facades\Converse;

Converse::agent('assistant', Assistant::class)
    ->connection('web');
```

An agent on the `web` connection must use the AI SDK's `RemembersConversations` trait, since Converse reads the messages that the browser displays from the agent's stored conversation.

Of course, handler bots also work on the `web` connection. On this connection, every message is a direct message. A handler that implements neither `HandlesDirectMessages` nor `HandlesMessages` will receive these messages in its `handleMention` method.

The `web` connection registers routes for sending messages, streaming the thread's events, and cancelling a turn. These routes use the middleware in the connection's `middleware` configuration option, which is `['web']` by default. Your [bot middleware](#middleware) will run for web turns as well.

Next, pass the chat's props to your page using the `Converse::chat` method. These props contain the authenticated user's latest thread with the bot, along with the URLs of the bot's routes. Since a chat belongs to the [authenticated user](#identifying-web-users), you should add the `auth` middleware to the page's route. Unless you [allow guests](#allowing-guests), when no user is authenticated, the `chat` method will throw an `AuthenticationException` and the bot's routes will respond with a `401` status code:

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

Finally, render the `Chat` component. The component receives the chat from your page and provides the thread's `messages`, along with a `composer` that holds the text the user is typing. The composer's `submit` function will send the draft and clear the input, while its `clear` function empties the draft without sending it. In addition, the `isAwaitingContent` function returns `true` while an answer has started but has no content yet, so you may display a "Thinking..." indicator:

```tsx tab=React
import { Chat } from "@laravel/converse-react";
import type { ChatPayload } from "@laravel/converse-react";

export default function ChatPage({ chat }: { chat: ChatPayload }) {
    return (
        <Chat chat={chat}>
            {({ messages, composer, isAwaitingContent }) => (
                <>
                    {messages.map((message) => (
                        <div key={message.key}>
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
        <div v-for="message in messages" :key="message.key">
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

Each message's `content` property contains the message's full text. For a turn that uses tools or reasoning, you may render the message's `parts` property instead, which lists the message's parts in the order they arrived. Unlike `isAwaitingContent`, the `isAwaitingNextPart` function also returns `true` after each of the message's tool calls returns, so you may display the "Thinking..." indicator below the parts until the answer continues.

A tool the AI provider runs itself, such as `WebSearch` or `WebFetch`, appears as a single `provider-tool` part for each call. Its `toolName` property contains the tool's name, its `state` property is `running` until the provider finishes the tool, then `complete` or `error`, and its `data` property contains the provider's latest details of the call, such as the search query.

A message's `citations` property lists the sources its answer cites, each once, with the source's `title`, `url`, and `host`, such as `laravel.com`, so you may show them below the answer.

To scroll each new prompt into view as the answer arrives, see the [scrolling the transcript](#scrolling-the-transcript) documentation.

The chat's `status` value contains the chat's current state, which may be `ready`, `submitted`, `streaming`, `resuming`, or `error`. For example, you may display a loading indicator while the status is `submitted` or `streaming`:

```tsx tab=React
<Chat chat={chat}>
    {({ messages, composer, status }) => (
        <>
            {/* ... */}

            {(status === "submitted" || status === "streaming") && <p>Answering...</p>}
        </>
    )}
</Chat>
```

```vue tab=Vue
<Chat :chat v-slot="{ messages, composer, status }">
    <!-- ... -->

    <p v-if="status === 'submitted' || status === 'streaming'">Answering...</p>
</Chat>
```

Since the messages a user sends during a turn are [queued](#sending-messages-from-the-browser) by default, you do not need to disable the form while the bot is answering.

A message's `id` property changes to the stored message's ID once the turn finishes, while its `key` property stays the same. So, you should key each rendered message by its `key` property, which keeps the message from mounting again when the turn finishes.

Converse sends Markdown to the browser, not HTML. While an answer is still arriving, its Markdown may be incomplete, such as a link that has not been closed yet. To display it, you may use the package's `renderStreamingMarkdown` function, which escapes the text and returns an HTML string that you may render using `dangerouslySetInnerHTML` in React or `v-html` in Vue:

```tsx tab=React
import { renderStreamingMarkdown } from "@laravel/converse-react";

{messages.map((message) => (
    <div
        key={message.key}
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
        :key="message.key"
        v-html="renderStreamingMarkdown(message.content)"
    />
</template>
```

<a name="scrolling-the-transcript"></a>
#### Scrolling the Transcript

Like most AI chat interfaces, the `Chat` component may scroll each new prompt to the top of the transcript and hold it there while the answer arrives below it. This way, the user reads the answer from its first line instead of following the bottom of the transcript as it grows.

To enable this behavior, pass the `composer.container` value to your scrollable element as its `ref`, add the package's `promptAttribute` to each user message, and render an empty element with the `composer.spacerStyle` style at the end of the scrollable element. The spacer gives the newest prompt enough room to reach the top of the transcript.

Since the transcript must scroll instead of the page, a full-page chat typically places the scrollable element above the form in a flex column that fills the screen. The chat scaffolded by the `converse:install` command already uses this layout:

```tsx tab=React
import { promptAttribute } from "@laravel/converse-react";

<div className="flex h-dvh flex-col">
    <div ref={composer.container} className="flex min-h-0 flex-1 flex-col gap-6 overflow-y-auto">
        {messages.map((message) => (
            <div key={message.key} {...(message.role === "user" ? { [promptAttribute]: "" } : {})}>
                {message.content}
            </div>
        ))}

        <div style={composer.spacerStyle} />
    </div>

    <form>{/* ... */}</form>
</div>
```

```vue tab=Vue
<script setup lang="ts">
import { promptAttribute } from "@laravel/converse-vue";
</script>

<template>
    <div class="flex h-dvh flex-col">
        <div :ref="composer.container" class="flex min-h-0 flex-1 flex-col gap-6 overflow-y-auto">
            <div
                v-for="message in messages"
                :key="message.key"
                v-bind="message.role === 'user' ? { [promptAttribute]: '' } : {}"
            >
                {{ message.content }}
            </div>

            <div :style="composer.spacerStyle" />
        </div>

        <form><!-- ... --></form>
    </div>
</template>
```

Within a layout that has its own header, such as a starter kit's app layout, the column should fill the space below the header instead of the whole screen.

By default, the `Chat` component anchors each new prompt 24 pixels below the top of the scrollable element. You may change this distance using the scrollable element's `scroll-padding-top` CSS property. The component reads the property for every new prompt, so the distance may also vary by breakpoint:

```tsx tab=React
<div ref={composer.container} className="overflow-y-auto scroll-pt-6 md:scroll-pt-12">
```

```vue tab=Vue
<div :ref="composer.container" class="overflow-y-auto scroll-pt-6 md:scroll-pt-12">
```

Alternatively, you may pass a number of pixels to the `anchorOffset` prop of the `Chat` component. The prop takes precedence over the CSS property:

```tsx tab=React
<Chat chat={chat} anchorOffset={48}>
```

```vue tab=Vue
<Chat :chat :anchor-offset="48">
```

Either way, you should space your messages at least this distance apart to keep the previous message out of view. The `gap-6` class above matches the default distance.

To leave the scroll position alone, such as for a chat in a sidebar, you may pass `false` to the `anchorPrompts` prop of the `Chat` component.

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
    'concurrent_turns' => env('CONVERSE_WEB_CONCURRENT_TURNS', 3),
],
```

By default, Converse will dispatch each web turn to your queue, so a [queue worker](/docs/{{version}}/queues#running-the-queue-worker) must be running. A turn may run for the number of seconds in the `run_timeout` option, which replaces the `CONVERSE_PROCESSING_TIMEOUT` value for web turns.

> [!WARNING]
> The [`retry_after`](/docs/{{version}}/queues#job-expiration) value of your queue connection must be greater than the `run_timeout` value. Otherwise, Converse will throw an exception when a user sends a message.

Converse will run the turn after sending the response when the `queue` option is `false` or your queue connection uses the `sync` driver, so you do not need a queue worker. However, this does not work with the `php artisan serve` command, since it is unable to finish a response early. Locally, you may use [Laravel Herd](https://herd.laravel.com) instead. The `run_timeout` option is not enforced for turns that run after the response.

<a name="streaming-and-polling"></a>
#### Streaming and Polling

By default, the browser reads each turn's events from a stream, which occupies a PHP worker for as long as the turn is active. You may answer chats without occupying a worker by setting the `CONVERSE_WEB_TRANSPORT` environment variable to `poll`:

```ini
CONVERSE_WEB_TRANSPORT=poll
```

With polling, the browser will request the thread's new events every `poll_interval` seconds, and answers will arrive in batches instead of token by token. You may also choose the transport for a single bot using the bot's `poll` or `stream` method. Both methods accept an interval in seconds:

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

<a name="limiting-turns"></a>
#### Limiting Turns

Each turn may prompt your AI provider, so Converse limits each user to starting 10 turns per minute with each bot, across all of their threads. Since a [guest](#allowing-guests) may start a new session to get a fresh limit, Converse also limits all guests on one IP address to 30 turns per minute with each bot. Messages that Converse refuses, such as a duplicate or a message sent while the thread is busy, do not count toward this limit. You may change this limit by defining the `converse-send` [rate limiter](/docs/{{version}}/routing#rate-limiting) within the `boot` method of your application's `AppServiceProvider`:

```php
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

RateLimiter::for('converse-send', function (Request $request) {
    return Limit::perMinute(30)->by(($request->user()?->id ?: $request->ip()).'|'.$request->route('bot'));
});
```

Like the default, this limiter keys each limit by the user and the bot, so each bot keeps its own limit. For a `web` connection with its own [`guard`](#identifying-web-users), you should read the user from that guard, such as `$request->user('admin')`. You may remove the limit by returning `Limit::none()` from your limiter. Since Converse counts a turn before the turn has a response, it does not support limits that use the `after` method.

Your limiter may also return several limits. For example, a daily limit bounds how much one user may spend on your AI provider, while the per-minute limit still stops bursts:

```php
RateLimiter::for('converse-send', function (Request $request) {
    $key = ($request->user()?->id ?: $request->ip()).'|'.$request->route('bot');

    return [
        Limit::perMinute(10)->by($key),
        Limit::perDay(200)->by($key),
    ];
});
```

Converse answers a message over the limit with a `429` response. The chat's [`errorCode` value](#handling-errors) then contains `rate_limited`, and its `error` value tells the user how many seconds to wait. The chat queues that message again, along with any the user sends in the meantime, and sends them once those seconds have passed. Its `waitingUntil` value contains the time the wait ends, in milliseconds since the epoch, and its `waitingSeconds` value counts down the seconds left once a second, so you may show the user how long is left:

```tsx tab=React
{waitingSeconds !== null && <p>Sending again in {waitingSeconds}s.</p>}
```

```vue tab=Vue
<p v-if="waitingSeconds !== null">Sending again in {{ waitingSeconds }}s.</p>
```

In addition, each user may have at most 3 turns running at once with each bot, across all of their threads. Converse answers a message beyond this number with a `429` response and the `concurrent_turn_limit` error code. You may change the number using the `CONVERSE_WEB_CONCURRENT_TURNS` environment variable:

```ini
CONVERSE_WEB_CONCURRENT_TURNS=5
```

A value of `0` allows any number of turns at once. You should not add Laravel's `throttle` middleware to the `web` connection's `middleware` option, since `throttle` would also limit the requests that stream and cancel turns.

<a name="paginating-messages"></a>
### Paginating Messages

In an [Inertia](https://inertiajs.com) application, `Converse::chat` sends the newest 50 messages of the thread as an Inertia scroll prop. You may change the number of messages using the `perPage` method:

```php
'chat' => Converse::chat('assistant')->perPage(20),
```

To load older messages as the user scrolls up, pass the chat's `infiniteScrollProps` to Inertia's `InfiniteScroll` component, placing only the messages inside the component:

```tsx tab=React
import { InfiniteScroll } from "@inertiajs/react";

<Chat chat={chat}>
    {({ messages, infiniteScrollProps }) => (
        <InfiniteScroll {...infiniteScrollProps!}>
            {messages.map((message) => (
                <article key={message.key}>{message.content}</article>
            ))}
        </InfiniteScroll>
    )}
</Chat>
```

```vue tab=Vue
<script setup lang="ts">
import { InfiniteScroll } from "@inertiajs/vue3";
</script>

<template>
    <Chat :chat v-slot="{ messages, infiniteScrollProps }">
        <InfiniteScroll v-bind="infiniteScrollProps!">
            <article v-for="message in messages" :key="message.key">
                {{ message.content }}
            </article>
        </InfiniteScroll>
    </Chat>
</template>
```

Without Inertia, `infiniteScrollProps` is `null` and the chat's props contain only the newest page of messages. The `ChatProps` instance returned by the `Converse::chat` method implements the `Illuminate\Contracts\Support\Arrayable` and `Jsonable` contracts, so you may also pass it to a Blade view or return it from a route.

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

Since the flashed value lasts for only one request, the chat will start one new thread. Once the user has sent a message in that thread, reloading the page will continue it.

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

In addition to the composer, you may send a message yourself by passing its text to the chat's `send` function. By default, the messages a user sends during a turn will be held in the browser and sent when the turn finishes. The chat's `queued` value contains these waiting messages. Since they exist only in the browser, reloading the page will discard them.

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

The `send` function resolves to `false` for a dropped message, and an interrupted turn stops at its next event. However, you will still be billed for the tokens your AI provider has already generated.

You may also stop a turn yourself using the `cancel` function. The partial answer will remain on screen.

A chat reads the thread only while a turn is running, so the messages a user sends from another tab or device will appear after the next send or page reload. To display them sooner, you may invoke the chat's `sync` function, which is also passed to the `Chat` component's ref. For example, you may invoke it whenever your application learns that the thread has changed, such as from a [broadcast event](/docs/{{version}}/broadcasting) listener:

```tsx tab=React
import { Chat, type ChatPayload, type ChatRef } from "@laravel/converse-react";
import { useRef } from "react";

export default function ChatPage({ chat }: { chat: ChatPayload }) {
    const conversation = useRef<ChatRef>(null);

    function onThreadChanged() {
        conversation.current?.sync();
    }

    return <Chat chat={chat} ref={conversation}>{/* ... */}</Chat>;
}
```

```vue tab=Vue
<script setup lang="ts">
import { Chat, type ChatPayload } from "@laravel/converse-vue";
import { useTemplateRef } from "vue";

defineProps<{ chat: ChatPayload }>();

const conversation = useTemplateRef("conversation");

function onThreadChanged() {
    conversation.value?.sync();
}
</script>

<template>
    <Chat ref="conversation" :chat>
        <!-- ... -->
    </Chat>
</template>
```

Converse dispatches the `WebTurnAccepted` and `WebTurnFinished` events as each turn starts and finishes. Both events provide the turn's `thread` and the thread's `owner`, so you may broadcast them on the owner's private channel. The broadcast needs no payload, since the `sync` function reads the changes from the thread's stream:

```php
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Laravel\Converse\Events\WebTurnAccepted;
use Laravel\Converse\Events\WebTurnFinished;

Event::listen(function (WebTurnAccepted|WebTurnFinished $event) {
    $owner = $event->owner();

    if ($owner instanceof User) {
        Broadcast::private("App.Models.User.{$owner->id}")->as('ChatUpdated')->send();
    }
});
```

Your page may then invoke the `onThreadChanged` function above from an Echo listener for the `.ChatUpdated` event. Since the `owner` method returns `null` for a guest's thread, this example reaches only signed-in users.

The `WebTurnAccepted` event's `isFirstTurn` method returns `true` for the first turn on a thread, so you may also refresh a list of the user's conversations.

<a name="sending-files-from-the-browser"></a>
### Sending Files From the Browser

The composer may carry files along with the draft. You may attach the files a user picks or pastes using the composer's `addFiles` function and remove one using its `removeFile` function. The composer's `files` value lists the attached files, and submitting the composer sends them with the draft:

```tsx tab=React
<form
    onSubmit={(event) => {
        event.preventDefault();
        composer.submit();
    }}
>
    <input
        type="file"
        multiple
        accept={composer.accept}
        onChange={(event) => {
            composer.addFiles(event.target.files ?? []);
            event.target.value = "";
        }}
    />

    {composer.files.map((file, index) => (
        <button
            key={`${file.name}-${index}`}
            type="button"
            onClick={() => composer.removeFile(file)}
        >
            Remove {file.name}
        </button>
    ))}

    <input
        value={composer.draft}
        onChange={(event) => composer.setDraft(event.target.value)}
    />

    <button type="submit">Send</button>
</form>
```

```vue tab=Vue
<script setup lang="ts">
function pickedFiles(event: Event): File[] {
    const input = event.target as HTMLInputElement;
    const files = Array.from(input.files ?? []);

    input.value = "";

    return files;
}
</script>

<template>
    <form @submit.prevent="composer.submit()">
        <input
            type="file"
            multiple
            :accept="composer.accept"
            @change="composer.addFiles(pickedFiles($event))"
        />

        <button
            v-for="(file, index) in composer.files"
            :key="`${file.name}-${index}`"
            type="button"
            @click="composer.removeFile(file)"
        >
            Remove {{ file.name }}
        </button>

        <input v-model="composer.draft" />

        <button type="submit">Send</button>
    </form>
</template>
```

Clearing the file input after each pick lets the user attach the same file again.

The composer's `accept` value contains the allowed MIME types for the file input's `accept` attribute. In addition, the composer checks each file against your [attachment limits](#attachments) as it is attached, so a file the server would reject never leaves the browser. The composer's `rejectedFiles` value lists the files it rejected, each with a `reason`:

```tsx tab=React
{composer.rejectedFiles.map(({ file, reason }, index) => (
    <p key={`${file.name}-${index}`}>
        {file.name}: {reason}
    </p>
))}
```

```vue tab=Vue
<p
    v-for="({ file, reason }, index) in composer.rejectedFiles"
    :key="`${file.name}-${index}`"
>
    {{ file.name }}: {{ reason }}
</p>
```

The browser knows only the type that a file's name suggests. Therefore, the composer leaves text files and files without a type to the server, which reads each file's contents.

You may also pass files to the `send` function, and a message may consist of files alone:

```ts
send("Here is the receipt.", { files: [file] });
```

The files appear on the user's message right away as `file` parts. Their `url` property contains a URL the browser may display the file from: an object URL for a file the user just sent, and a signed link for a file in a stored message. A signed link works only for the thread's owner and expires after the number of seconds in the `CONVERSE_ATTACHMENTS_URL_TTL` environment variable, which defaults to one day. The browser shows images, audio, and video from a signed link in place, while it downloads other files.

Converse stores the files on your attachment disk, like the [files sent on other platforms](#attachments). A handler receives them from the message's `attachments` method, and an [agent](#ai-agents) receives them as attachments of its prompt.

The server applies the same [attachment limits](#attachments) and rejects a message that exceeds them with a `422` status code. The chat's `validationErrors` value then lists each file's errors under `files.0`, `files.1`, and so on, and the errors about the files as a whole, such as a message carrying too many, under `files`. Only a message may carry files, so a request that answers an [approval](#approving-tools-in-the-browser) or sends a slash command with files is rejected the same way.

The browser sends a message carrying files as a multipart request. PHP drops a file larger than its `upload_max_filesize` setting, while PHP's `post_max_size` setting and your web server's request size limit, such as Nginx's `client_max_body_size`, reject a larger message with a `413` status code. Therefore, these settings should allow the largest file and the largest message your attachment limits accept.

<a name="approving-tools-in-the-browser"></a>
### Approving Tools in the Browser

A message that waits on a [tool approval](#tool-approvals) has the `awaiting_approval` status, and its `approvals` property lists each tool call that is waiting. You should render the approvals on the message that requested them, invoking the `approve` or `reject` function with the approval's ID:

```tsx tab=React
<Chat chat={chat}>
    {({ messages, can, approve, reject, streaming }) =>
        messages.map((message) => (
            <article key={message.key}>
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
    <article v-for="message in messages" :key="message.key">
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

The chat's `pendingApprovals` value contains the approvals of the newest message that is awaiting approval, so you may also render them outside of the transcript, such as above the form.

A turn may pause on several tool calls at once. In that case, the `approve` and `reject` functions hold each decision until every tool call has one, then send all of the decisions in a single request. Until then, the chat's `decisions` value contains the decisions made so far, keyed by approval ID, so you may show which approvals the user has answered:

```tsx tab=React
{decisions[approval.id] && <p>Waiting for the other approvals...</p>}
```

```vue tab=Vue
<p v-if="decisions[approval.id]">Waiting for the other approvals...</p>
```

You may also send every decision at once using the chat's `respond` function, which accepts the decisions keyed by approval ID:

```ts
await respond({
    "call-1": { action: "approve" },
    "call-2": { action: "reject" },
});
```

Converse dispatches the `WebApprovalRequested` event when a turn pauses for approval, and the `WebApprovalResolved` event when the browser sends its decisions. Both events provide the `thread` and the pending `approvals`. In addition, the `WebApprovalResolved` event's `decisionFor` method returns the decision on a given approval.

<a name="reacting-to-the-chat"></a>
### Reacting to the Chat

The `Chat` component's `onToolResult` callback receives a tool call's part as soon as the tool returns its result. Since an agent's tools may change your application's data, you may use this callback to reload the affected props of your Inertia page:

```tsx tab=React
<Chat chat={chat} onToolResult={() => router.reload({ only: ["todos"] })}>
```

```vue tab=Vue
<Chat :chat :on-tool-result="() => router.reload({ only: ['todos'] })">
```

The part contains the tool call's `toolName`, `input`, `output`, and `errorText`, and its `state` is `complete`, `error`, or `denied`. For a tool call that paused for [approval](#approving-tools-in-the-browser), the callback runs after the user answers the approval.

The `onFinish` callback receives the bot's message after each turn. A turn that pauses for approval also ends, so the message's `status` may be `awaiting_approval`:

```tsx tab=React
<Chat chat={chat} onFinish={(message) => console.log(message.content)}>
```

```vue tab=Vue
<Chat :chat :on-finish="(message) => console.log(message.content)">
```

Both callbacks also run for the turns the user sends from another tab or device, once the chat reads them, such as after you invoke its [`sync` function](#sending-messages-from-the-browser). However, a chat that returns after the thread's events were [pruned](#pruning-threads) catches up from the thread's transcript instead, without running either callback.

Finally, the `onEvent` callback receives each AG-UI event of the bot's answer as it arrives, so you may react to anything the other callbacks do not cover.

<a name="handling-errors"></a>
### Handling Errors

After a failed request, the message remains on screen and the chat's `error` value contains the error message. You may send the failed request again using the `retry` function, or dismiss the error using the `clearError` function. However, since handler bots do not replay failed turns, you should check the `can.retry` value before offering to retry:

```tsx tab=React
<Chat chat={chat}>
    {({ messages, composer, error, can, retry, clearError }) => (
        <>
            {/* ... */}

            {error && (
                <div>
                    <p>{error}</p>

                    {can.retry && <button onClick={() => retry()}>Retry</button>}

                    <button onClick={() => clearError()}>Dismiss</button>
                </div>
            )}
        </>
    )}
</Chat>
```

```vue tab=Vue
<Chat :chat v-slot="{ messages, composer, error, can, retry, clearError }">
    <!-- ... -->

    <div v-if="error">
        <p>{{ error }}</p>

        <button v-if="can.retry" @click="retry()">Retry</button>

        <button @click="clearError()">Dismiss</button>
    </div>
</Chat>
```

In addition to the `error` message, the chat's `errorCode` value contains a machine-readable code, such as `approval_mismatch` when the user answers an approval request that is no longer pending. For a request that the server rejects with a `422` status code, the `validationErrors` value contains the validation errors, keyed by field name. For example, the server rejects a message carrying a file that exceeds your [attachment limits](#attachments). The `clearError` function clears all three values.

To run code whenever a request fails, you may pass an `onError` function to the `Chat` component:

```tsx tab=React
<Chat chat={chat} onError={(error) => console.error(error)}>
```

```vue tab=Vue
<Chat :chat :on-error="(error) => console.error(error)">
```

<a name="identifying-web-users"></a>
### Identifying Web Users

By default, a web chat belongs to the user authenticated by your application's default guard. You may use a different guard, such as the guard for your administration panel, by setting the `guard` option of the `web` connection. Then, you should protect the page that renders the chat using the same guard, such as with the `auth:admin` middleware:

```php
'guard' => 'admin',
```

A chat may also belong to something other than the authenticated user, such as the user's current team member. To resolve it, you may provide a closure to the `Converse` facade's `resolveUsersUsing` method. The closure receives the incoming request and the name of the web connection. Typically, this method should be invoked in the `boot` method of your application's `AppServiceProvider`:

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

The resolver should return an Eloquent model or an object with an `id` property. Since the resolver determines whose chat a request may access, it should return only a user that the request is allowed to chat as. Converse ignores the `guard` option once a resolver is defined, so you should retrieve the user from the guard you need, such as `$request->user('admin')`.

On the `web` connection, the `user` method of each bot event returns the resolved user, built from the user's identifier and `name` attribute. You may customize the user that is provided to your bots by defining a `toConverseUser` method on your `User` model, or on the model returned by your resolver:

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

By default, Converse refuses chats from visitors who are not signed in. You may allow guests to chat by setting the `guests` option of the `web` connection to `true`. Since a guest chat runs your agent for anyone who visits your page, you should also rate limit the connection's routes:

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

Since each web connection has its own routes and options, you may also define a second web connection for guests, such as one with a stricter rate limit. Signed-in users may continue to use the `web` connection:

```php
'guest' => [
    'driver' => 'web',
    'middleware' => ['web', 'throttle:10,1'],
    'guests' => true,
],
```

Then, register the bot on both connections, and pass the guest connection's name to the `Converse::chat` method on the page that guests visit:

```php
Converse::agent('sales', SalesAgent::class)
    ->connection('web', 'guest');
```

```php
'chat' => Converse::chat('sales', connection: 'guest'),
```

<a name="building-your-own-chat"></a>
### Building Your Own Chat

The `Chat` component is the recommended way to render a chat. However, the component is built on the `useChat` hook and composable, which return the same chat values without rendering anything. You may use them directly to build your own chat component, wiring up the composer and the [transcript scrolling](#scrolling-the-transcript) yourself:

```tsx tab=React
import { useChat, type ChatPayload } from "@laravel/converse-react";

export default function ChatPage({ chat }: { chat: ChatPayload }) {
    const { messages, send, status } = useChat(chat);

    // ...
}
```

```vue tab=Vue
<script setup lang="ts">
import { useChat, type ChatPayload } from "@laravel/converse-vue";

const props = defineProps<{ chat: ChatPayload }>();

const { messages, send, status } = useChat(() => props.chat);
</script>
```

In Vue, you should pass the payload as a getter, so that partial reloads and older pages of messages update the transcript. The [React](https://github.com/laravel/converse/tree/0.x/packages/react#readme) and [Vue](https://github.com/laravel/converse/tree/0.x/packages/vue#readme) packages document every option `useChat` accepts.

<a name="custom-drivers"></a>
## Custom Drivers

You may support another chat platform by registering a custom driver using the `Converse` facade's `extend` method. Typically, this method should be invoked in the `boot` method of your application's `AppServiceProvider`:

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

The `events` method should yield a bot event for each message in the payload. To let Converse ignore duplicate webhooks, you should give each message its platform ID using the `withId` method, and give each bot event the platform's event ID using the `withEventId` method. In addition, you should mark the bot's own messages using the `isSelf` argument of their `User`, so that Converse ignores them:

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

A driver may also implement the `ProvidesSetup` interface so the `converse:setup` Artisan command can connect its platform. The interface's `setup` method receives a `Laravel\Converse\Setup` instance and may use [Laravel Prompts](/docs/{{version}}/prompts) to ask for anything the platform requires:

```php
use Laravel\Converse\Setup;

use function Laravel\Prompts\password;

/**
 * Connect the platform to the bot.
 */
public function setup(Setup $setup): void
{
    $token = password('Bot token', required: true);

    $setup->writeEnvironment([
        'bot_token' => $token,
        'webhook_secret' => $setup->webhookSecret(),
    ]);

    // Register $setup->webhookUrl() with the platform using $token...
}
```

The `webhookUrl` method asks for your application's public URL and returns the bot's webhook URL. The `webhookSecret` method returns the connection's configured secret or a new random one. The `writeEnvironment` method writes each changed value to your `.env` file under a variable named after the connection and key, such as `DISCORD_BOT_TOKEN`, and to the connection's configuration. The driver instance running `setup` keeps its original configuration.

<a name="pruning-threads"></a>
## Pruning Threads

Converse keeps threads and web chat events for the number of days in the `CONVERSE_STORAGE_RETENTION` environment variable, which defaults to 60. A thread, along with its messages and stored attachments, becomes prunable once it has had no activity for that many days and has no subscription. Converse does not prune the conversations that the AI SDK stores for your agents.

The `Thread` and `ThreadEvent` models are [prunable](/docs/{{version}}/eloquent#pruning-models). However, since the `model:prune` command finds only the models in your application's `app/Models` directory, you should pass Converse's models to the command when scheduling it in your application's `routes/console.php` file:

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

In your tests, you typically will not want to send messages to Slack or Telegram. You may use the `Converse` facade's `fake` method to record what your bots send instead of sending it. Then, you may send an incoming event to your bot using the `incoming` method and make assertions against the fake.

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

To inspect a message more closely, you may pass a closure to the `assertSent`, `assertNotSent`, `assertEdited`, `assertNotEdited`, `assertAttachmentSent`, `assertAttachmentNotSent`, and `assertDirectMessageSent` assertions. The closure receives the message's content, which is a string, a `Markdown` instance, or a card, along with the thread it was sent to:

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

For agents whose tools look up users or download attachments, you may give the fake the data it should return using the `withUsers` and `withAttachmentContents` methods. In addition, the `withUsers` and `withChannels` methods provide the users and channels that the `@user` and `#channel` destinations of your [schedules](#scheduled-turns) resolve to:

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

With the `sync` queue driver, the turn will have finished by the time the request returns.
