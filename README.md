# Laravel Converse

- [Introduction](#introduction)
- [Installation](#installation)
- [Configuration](#configuration)
    - [Slack](#slack)
    - [Telegram](#telegram)
    - [Webhooks](#webhooks)
- [Defining Bots](#defining-bots)
    - [Creating Handlers](#creating-handlers)
    - [Handler Contracts](#handler-contracts)
    - [Message Routing](#message-routing)
    - [Subscriptions](#subscriptions)
    - [Debouncing](#debouncing)
    - [Middleware](#middleware)
    - [Listing Bots](#listing-bots)
- [Talking From the Terminal](#talking-from-the-terminal)
- [Talking From the Browser](#talking-from-the-browser)
    - [The Chat Endpoint](#the-chat-endpoint)
    - [Approvals](#approvals)
    - [Cards and Status](#cards-and-status)
    - [Agent Events](#agent-events)
- [Bot Events](#bot-events)
    - [Messages](#messages)
    - [Commands](#commands)
    - [Actions](#actions)
    - [Reactions](#reactions)
- [Interacting With Threads](#interacting-with-threads)
    - [Sending Messages](#sending-messages)
    - [Editing and Deleting Messages](#editing-and-deleting-messages)
    - [Ephemeral Messages](#ephemeral-messages)
    - [Reactions and Typing Indicators](#reactions-and-typing-indicators)
    - [Thread Meta](#thread-meta)
    - [Message History](#message-history)
    - [Channels](#channels)
    - [Direct Messages](#direct-messages)
    - [Capabilities](#capabilities)
    - [Mentioning Users](#mentioning-users)
- [Cards](#cards)
    - [Card Elements](#card-elements)
    - [Buttons and Actions](#buttons-and-actions)
    - [Action Callbacks](#action-callbacks)
    - [Raw Platform Payloads](#raw-platform-payloads)
- [Attachments](#attachments)
    - [Receiving Attachments](#receiving-attachments)
    - [Sending Attachments](#sending-attachments)
- [AI Agents](#ai-agents)
    - [Agent-Driven Bots](#agent-driven-bots)
    - [Overriding Agent Behavior](#overriding-agent-behavior)
    - [Conversation Memory](#conversation-memory)
    - [Agent Tools](#agent-tools)
    - [Agent Cards](#agent-cards)
    - [Tool Approvals](#tool-approvals)
    - [Steering](#steering)
    - [Scheduled Turns](#scheduled-turns)
- [Custom Drivers](#custom-drivers)
- [Testing](#testing)

## Introduction

Laravel Converse provides an expressive, unified API for building chat bots on Slack and Telegram. Converse normalizes each platform's webhooks into a small set of bot events, routes those events to your own handler classes, and gives you a single `Thread` object for replying, reacting, editing, and more, regardless of the platform the conversation is on.

Converse also integrates with [Laravel AI](https://github.com/laravel/ai), allowing you to attach an AI agent to a bot in a single line. Converse manages the agent's conversation memory, streams platform typing indicators while the agent works, exposes thread-aware tools to the agent, and asks the user for approval before the agent runs sensitive tools.

You may also run every bot [from your terminal](#talking-from-the-terminal), which allows you to talk to it during development without registering a webhook. Additional platforms may be added via Socialite-style [custom drivers](#custom-drivers).

## Installation

To get started, install Converse via the Composer package manager:

```shell
composer require laravel/converse
```

Next, you should publish and run the Converse migrations. Converse stores threads, message transcripts, subscriptions, and pending tool approvals in your database:

```shell
php artisan vendor:publish --tag=converse-migrations
php artisan migrate
```

Finally, you may publish the Converse configuration file and the `routes/bot.php` file where your bots are registered:

```shell
php artisan vendor:publish --tag=converse-config
php artisan vendor:publish --tag=converse-bots
```

## Configuration

Every chat platform your bots use is configured as a "connection" in the `connections` array of your application's `config/converse.php` configuration file. Each connection names a driver along with its own credentials, and a single platform may appear multiple times with different tokens:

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

    'web' => [
        'driver' => 'web',
        'middleware' => ['web', 'auth'],
    ],
],
```

The `terminal` and `web` connections need no credentials: they let you talk to a bot [from your terminal](#talking-from-the-terminal) and [from a browser](#talking-from-the-browser).

### Slack

Converse receives Slack events through a Slack application you create in your own workspace. You may create this application from a manifest, which includes every scope and event Converse needs.

First, head to [api.slack.com/apps](https://api.slack.com/apps), click **Create New App**, choose **From a manifest**, and select the workspace the bot should live in. Then, paste the manifest below, replacing `support` with your bot's name and each URL with your own [webhook URL](#webhooks):

```yaml
display_information:
  name: support
features:
  bot_user:
    display_name: support
    always_online: true
  slash_commands:
    - command: /support
      url: https://your-app.laravel.cloud/converse/support/slack
      description: Talk to the support bot
      usage_hint: help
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
  pkce_enabled: false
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
  org_deploy_enabled: false
  socket_mode_enabled: false
  token_rotation_enabled: false
  is_mcp_enabled: false
```

Every URL in the manifest is the same Converse webhook URL: slash commands, events, and card button clicks all arrive on it. Slack verifies the URL by sending a challenge request the moment the application is created, so your application must already be reachable at that URL. Deploy it first: [Laravel Cloud](https://cloud.laravel.com) gives each environment a free `laravel.cloud` domain, or you may attach a domain you own.

Next, from your Slack application's **Install App** page, install the application into your workspace and copy the "Bot User OAuth Token", which begins with `xoxb-`, into the `SLACK_BOT_TOKEN` environment variable. Then, from the **Basic Information** page, copy the "Signing Secret" into the `SLACK_WEBHOOK_SECRET` environment variable. Slack signs every webhook with that secret and Converse rejects any request that does not match it:

```ini
SLACK_BOT_TOKEN=xoxb-your-bot-token
SLACK_WEBHOOK_SECRET=your-signing-secret
```

Finally, invite the bot to the channels it should listen to by sending `/invite @support` in each one. The bot receives direct messages without an invitation.

If you created your application without the manifest, or your webhook URL changes, you may configure each piece by hand.

To turn on event subscriptions, head to your Slack application's **Event Subscriptions** page, click **Enable Events**, and enter your webhook URL as the "Request URL". Slack immediately sends a challenge request to that URL, so wait for it to display "Verified" before continuing. Then, under "Subscribe to bot events", add the `app_mention`, `message.channels`, `message.groups`, `message.im`, `message.mpim`, `reaction_added`, and `reaction_removed` events and save your changes.

To turn on interactivity, which delivers the clicks on your [card buttons](#buttons-and-actions), head to your Slack application's **Interactivity & Shortcuts** page, toggle "Interactivity" on, and enter the very same webhook URL as the "Request URL". Without this, your cards will render but their buttons will never reach your handler.

To register a [slash command](#commands), head to your Slack application's **Slash Commands** page and click **Create New Command**. Enter the command itself, such as `/support`, the same webhook URL as the "Request URL", a short description, and an optional usage hint. Leave "Escape channels, users, and links sent to your app" unchecked so your handler receives the raw text the user typed. Every command you create arrives in your handler's `handleCommand` method with its leading slash stripped.

Slack requires you to reinstall the application whenever its scopes change.

### Telegram

Telegram bots are created by talking to [@BotFather](https://t.me/botfather). Send `/newbot`, choose a display name and a username ending in `bot`, and BotFather replies with your bot's token. Place the token in the `TELEGRAM_BOT_TOKEN` environment variable and the username, without its leading `@`, in the `TELEGRAM_BOT_USERNAME` variable so Converse can detect mentions in group chats:

```ini
TELEGRAM_BOT_TOKEN=123456789:your-bot-token
TELEGRAM_BOT_USERNAME=support_bot
```

Unlike Slack, Telegram lets you choose your own webhook secret. You may generate one using the `converse:webhook-secret` Artisan command, which writes the secret to your environment file:

```shell
php artisan converse:webhook-secret telegram
```

Next, register your [webhook URL](#webhooks) with Telegram, passing the same secret and the updates Converse understands. The URL is your application's `APP_URL` followed by `/converse/{bot}/{connection}`, so build it from your environment rather than typing it by hand:

```shell
curl -X POST "https://api.telegram.org/bot${TELEGRAM_BOT_TOKEN}/setWebhook" \
    -d "url=${APP_URL}/converse/support/telegram" \
    -d "secret_token=${TELEGRAM_WEBHOOK_SECRET}" \
    -d "allowed_updates=[\"message\",\"edited_message\",\"channel_post\",\"edited_channel_post\",\"callback_query\",\"message_reaction\"]"
```

`APP_URL` must be the publicly reachable HTTPS URL of your application; a mismatched URL is the most common reason Telegram silently stops delivering updates. You may confirm what Telegram currently has registered by calling the `getWebhookInfo` API.

Telegram delivers the secret in the `X-Telegram-Bot-Api-Secret-Token` header of every webhook and Converse rejects any request that does not match it.

By default, a Telegram bot only receives group messages that mention it or reply to it. If your bot should see every message in a group, send `/setprivacy` to BotFather, select your bot, and choose "Disable". To have Telegram autocomplete your bot's [slash commands](#commands), send `/setcommands` to BotFather and list them one per line:

```text
help - Show what this bot can do
status - Check the status of your ticket
```

### Webhooks

Converse registers a single webhook route for every bot and connection pair:

```text
{APP_URL}/converse/{bot}/{connection}
```

For example, a bot named `support` on the `telegram` connection receives its webhooks at `{APP_URL}/converse/support/telegram`, where `APP_URL` is the value from your application's environment. You should register this URL with each platform: as the "Request URL" of your Slack application's event subscriptions and interactivity settings, or via Telegram's `setWebhook` API.

Webhook requests are verified and acknowledged immediately; the real work happens in a queued `HandleInboundEvent` job. You may choose the queue connection and queue name used for that work via the `queue` options in your `converse` configuration file. Converse does not discard inbound messages. A message that arrives while the bot is working on the same thread is added to the next turn.

## Defining Bots

Bots are registered in your application's `routes/bot.php` file using the `Converse` facade. A bot is given a name, a handler class, and the connections it listens on:

```php
use App\Bots\SupportBot;
use Laravel\Converse\Facades\Converse;

Converse::bot('support', SupportBot::class)
    ->connection('slack', 'telegram');
```

### Creating Handlers

To create a handler class, run the `make:bot` Artisan command:

```shell
php artisan make:bot SupportBot
```

The generated class lives in `app/Bots` and implements the `HandlesMentions` contract:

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

Handlers are resolved from the service container, so you may type-hint any dependencies your handler needs in its constructor.

### Handler Contracts

A handler opts into events by implementing one or more contracts from the `Laravel\Converse\Contracts` namespace. Each contract adds a single method to your handler:

| Contract | Method | Receives |
| --- | --- | --- |
| `HandlesMentions` | `handleMention` | Messages that mention the bot |
| `HandlesDirectMessages` | `handleDirectMessage` | Messages sent directly to the bot |
| `HandlesSubscribedMessages` | `handleSubscribedMessage` | Messages in [subscribed threads](#subscriptions) |
| `HandlesMessages` | `handleMessage` | Any message not matched above |
| `HandlesMessageUpdates` | `handleMessageUpdate` | Edited messages |
| `HandlesMessageDeletions` | `handleMessageDeletion` | Deleted messages |
| `HandlesCommands` | `handleCommand` | Slash commands |
| `HandlesActions` | `handleAction` | Button clicks and other interactions |
| `HandlesReactions` | `handleReaction` | Emoji reactions |
| `HandlesFallback` | `handleFallback` | Every event without a dedicated handler |

### Message Routing

An incoming message is routed to the first matching handler: direct messages reach `handleDirectMessage`, messages in subscribed threads reach `handleSubscribedMessage`, mentions reach `handleMention`, and everything else falls through to `handleMessage`. Messages sent by the bot itself are ignored.

Events with no matching handler are given to `handleFallback` when the handler implements `HandlesFallback`.

### Subscriptions

Subscribing a thread routes every future message in that thread to your `handleSubscribedMessage` method, allowing a bot to follow a conversation after being mentioned once:

```php
public function handleMention(Message $message): void
{
    $message->thread()->subscribe();

    $message->thread()->send('I will follow this thread from now on.');
}
```

You may stop following a thread using the `unsubscribe` method, and check the current state using `isSubscribed`.

### Debouncing

Each thread's work is serialized: one turn runs at a time, and the newest message drives the turn. Messages that arrive while a turn is running ride along into the next turn, and the `batch` method returns every message the turn covers, in order:

```php
public function handleSubscribedMessage(Message $message): void
{
    foreach ($message->batch() as $turn) {
        // ...
    }
}
```

The `others` method returns the messages of the turn other than the driving message.

You may also delay processing to collect rapid-fire messages into a single turn using the `debounce` method, which accepts a number of seconds:

```php
Converse::bot('support', SupportBot::class)
    ->connection('slack')
    ->debounce(3);
```

### Middleware

Middleware may inspect, rewrite, or drop an event before it reaches any handler or agent. Register middleware on the bot using the `middleware` method, which accepts class names, closures, or instances:

```php
use App\Bots\Middleware\OnlyAllowedUsers;

Converse::agent('support', SupportAgent::class)
    ->connection('slack')
    ->middleware(OnlyAllowedUsers::class);
```

To create a middleware class, run the `make:bot-middleware` Artisan command:

```shell
php artisan make:bot-middleware OnlyAllowedUsers
```

The generated class lives in `app/Bots/Middleware`. Middleware classes are resolved from the service container and follow the same shape as HTTP middleware. Call `$next` to pass the event along, or return without calling it to drop the event entirely:

```php
namespace App\Bots\Middleware;

use Closure;
use Laravel\Converse\Contracts\BotEvent;

class OnlyAllowedUsers
{
    public function handle(BotEvent $event, Closure $next): mixed
    {
        if (! in_array($event->user()->id(), ['U123', 'U456'])) {
            $event->thread()->send('Sorry, this bot is private.');

            return null;
        }

        return $next($event);
    }
}
```

Since events are immutable values, you may pass a derived event downstream to rewrite what your handlers and agent receive:

```php
Converse::bot('support', SupportBot::class)
    ->connection('slack')
    ->middleware(fn (BotEvent $event, Closure $next) => $next(
        $event instanceof Message ? $event->withText(trim($event->text())) : $event
    ));
```

Middleware runs for every event type, including slash commands, actions, and reactions. Check the event's class inside the middleware when a rule should apply to only some of them.

### Listing Bots

To review every bot your application has registered, along with its handlers, connections, debounce, and schedules, run the `converse:list` Artisan command:

```shell
php artisan converse:list
```

## Talking From the Terminal

Every bot may be run from your terminal, without Slack, Telegram, or a deployment. To start a conversation, run the `converse:chat` Artisan command:

```shell
php artisan converse:chat support
```

Whatever you type reaches your bot as a direct message, and the bot's replies are printed as they are sent, including its typing status and the name of each tool an [agent](#ai-agents) runs. A line beginning with a slash arrives as a [command](#commands) instead, so `/help` reaches your `handleCommand` method. Type `exit` to leave.

## Talking From the Browser

Bots bound to the `web` connection answer over [server-sent events](https://developer.mozilla.org/en-US/docs/Web/API/Server-sent_events), so a browser or any HTTP client may talk to them without Slack or Telegram. The reply streams as it is generated. Bind the connection to expose the bot:

```php
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)->connection('web');
```

That bot now answers `POST /converse/support/web`, speaking the [AG-UI protocol](https://github.com/laravel/chat), so [`@laravel/chat-vue`](https://www.npmjs.com/package/@laravel/chat-vue) and [`@laravel/chat-react`](https://www.npmjs.com/package/@laravel/chat-react) drive it with no server code of your own:

```tsx
import { Chat } from '@laravel/chat-react';

<Chat agent={{ endpoint: '/converse/support/web' }}>
    {({ messages, send, status }) => (
        // ...
    )}
</Chat>
```

### The Chat Endpoint

Post the conversation, the run, and the newest message. Only the newest message travels, since Converse already stores the rest:

```json
{
    "threadId": "c1",
    "runId": "r1",
    "messages": [{"id": "m1", "role": "user", "content": "How do I reset my password?"}]
}
```

Send an empty `threadId` to start a conversation. Converse assigns one and names it in the `RUN_STARTED` event, and the client sends that value from then on. A `threadId` may contain letters, numbers, dashes, and underscores.

The response is a stream of AG-UI events:

```
data: {"type":"RUN_STARTED","threadId":"c1","runId":"r1"}

data: {"type":"TEXT_MESSAGE_START","messageId":"9d1f...","role":"assistant"}

data: {"type":"TEXT_MESSAGE_CONTENT","messageId":"9d1f...","delta":"You may reset"}

data: {"type":"TEXT_MESSAGE_END","messageId":"9d1f..."}

data: {"type":"RUN_FINISHED","threadId":"c1","runId":"r1","messageId":"9d1f...","userMessageId":"m1"}
```

Every run begins with `RUN_STARTED` and ends with either `RUN_FINISHED` or `RUN_ERROR`. The `messageId` of a finished run is the id Converse stored, so a client may adopt it in place of the one it invented.

The signed-in user identifies the thread, so two people who use the same `threadId` never see each other's messages. The route is the only unsigned entry point Converse exposes: guard it with the `middleware` array of the connection, which is applied to the route:

```php
'web' => [
    'driver' => 'web',
    'middleware' => ['web', 'auth'],
],
```

The default `web` group verifies CSRF tokens, so a browser must send its `X-CSRF-TOKEN` header and a client that cannot must be excluded from that middleware.

### Approvals

A run that needs a [tool approval](#tool-approvals) finishes with an interrupt rather than an answer:

```json
{
    "type": "RUN_FINISHED",
    "outcome": {
        "type": "interrupt",
        "interrupts": [{
            "id": "9f2c...",
            "reason": "Approval required",
            "metadata": {"kind": "tool_approval", "toolName": "deleteDeployment", "input": {}}
        }]
    }
}
```

Answer it by posting the decision, which resumes the paused run:

```json
{
    "threadId": "c1",
    "runId": "r2",
    "messages": [],
    "resume": [{"interruptId": "9f2c...", "status": "resolved", "payload": {"approved": true}}]
}
```

> [!NOTE]
> Converse decides every tool in one approval together, so an approval is one interrupt however many tools it covers. Each of them is listed under `metadata.tools`.

### Cards and Status

A [card](#cards) reaches the browser twice: as the text that stands in for it, and as a `CUSTOM` event carrying the controls you may press:

```json
{
    "type": "CUSTOM",
    "name": "converse.card",
    "value": {
        "messageId": "9d1f...",
        "title": "Deploy?",
        "text": "Deploy?",
        "actions": [{"id": "yes", "label": "Ship it", "value": "go", "style": "primary"}]
    }
}
```

A typing status arrives the same way, as `converse.status` with a `label`. Both reach `@laravel/chat` as `data-converse.card` and `data-converse.status` message parts, so a client that ignores them still renders the text.

### Agent Events

Everything an [agent](#ai-agents) streams reaches the browser, not only its answer. Reasoning arrives as `REASONING_MESSAGE_*`, each tool call as `TOOL_CALL_START`, `TOOL_CALL_ARGS`, and `TOOL_CALL_END`, and its outcome as `TOOL_CALL_RESULT`:

```json
{
    "type": "TOOL_CALL_RESULT",
    "messageId": "result-1",
    "toolCallId": "tool-1",
    "content": "Two pages.",
    "role": "tool"
}
```

A tool that was rejected or failed carries the reason in `metadata`, so a client never leaves the call waiting:

```json
{"metadata": {"error": "Rejected.", "denied": true}}
```

Each round trip to the provider is bracketed by `STEP_STARTED` and `STEP_FINISHED`, and the tokens it spent are reported on `RUN_FINISHED`:

```json
{
    "type": "RUN_FINISHED",
    "usage": [{"provider": "openai", "model": "gpt-5", "inputTokens": 12, "outputTokens": 8, "totalTokens": 20}],
    "metadata": {"finishReason": "stop"}
}
```

Citations arrive as a `citation` custom event, and a provider's own tools as `provider-tool`.

> [!NOTE]
> The run happens inside the request rather than on your queue, so each conversation in flight holds a PHP worker until it finishes. Give the route its own PHP-FPM pool, or serve your application with [Octane](https://laravel.com/docs/octane), before you expect many conversations at once.

Sending a second message while a run is still streaming [steers](#steering) the run that is already going, exactly as it does on Slack. The second request finishes with no message of its own, and the revised answer continues on the stream that is already open, so leave it open until you receive its `RUN_FINISHED`.

Nothing is lost when a client disconnects: the run finishes and the whole conversation is stored in your database, so a reloaded page may replay a thread through its [message history](#message-history).

## Bot Events

### Messages

The `Laravel\Converse\BotEvents\Message` event describes an inbound message. Every value is read through a method, and it exposes the message text, the sending user, attachments, and edit metadata:

```php
public function handleDirectMessage(Message $message): void
{
    $message->text();
    $message->user()->id();
    $message->user()->name();
    $message->sentAt();
    $message->isMention();
    $message->isDirectMessage();
    $message->attachments();

    if ($message->isEdited()) {
        $message->editedAt();
    }
}
```

Every event provides a `thread` method returning the [`Thread`](#interacting-with-threads) the event belongs to.

### Commands

Slash commands reach the `handleCommand` method as a `Command` event. The `command` method returns the command name without its leading slash, while `text` returns everything typed after it:

```php
use Laravel\Converse\BotEvents\Command;

public function handleCommand(Command $command): void
{
    match ($command->command()) {
        'ping' => $command->thread()->send('pong'),
        'help' => $command->thread()->send($this->help()),
        default => $command->thread()->send("Unknown command [/{$command->command()}]."),
    };
}
```

### Actions

When a user clicks a [card button](#buttons-and-actions), your `handleAction` method receives an `Action` event carrying the button's action ID, its optional value, and the message the card was attached to:

```php
use Laravel\Converse\BotEvents\Action;

public function handleAction(Action $action): void
{
    match ($action->actionId()) {
        'approve-refund' => $this->approve($action->value()),
        'deny-refund' => $this->deny($action->value()),
    };
}
```

### Reactions

Emoji reactions reach the `handleReaction` method as a `Reaction` event. The `isAdded` method indicates whether the reaction was added or removed, and the `is` method compares emoji across platform formats:

```php
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Enums\Emoji;

public function handleReaction(Reaction $reaction): void
{
    if ($reaction->is(Emoji::ThumbsUp) && $reaction->isAdded()) {
        $reaction->thread()->send('Glad you liked it!');
    }
}
```

## Interacting With Threads

The `Laravel\Converse\Thread` object is your handle on a conversation. Every bot event returns one via its `thread` method, and you may build one manually for outbound work:

```php
use Laravel\Converse\Facades\Converse;

$thread = Converse::bot('support')->thread('slack', 'C0123456789');
```

### Sending Messages

The `send` method delivers plain text, [Markdown](#sending-messages), or a [card](#cards) to the thread and returns a `SentMessage` instance:

```php
$sent = $thread->send('Deployment complete.');
```

To send formatted text, wrap standard Markdown in the `Markdown` value object. Each driver renders it using the platform's own formatting syntax:

```php
use Laravel\Converse\Markdown;

$thread->send(Markdown::make('**Deployment complete** - see the [release notes](https://example.com).'));
```

### Editing and Deleting Messages

You may edit or delete a message the bot previously sent using the `edit` and `delete` methods on its `SentMessage` instance:

```php
$sent = $thread->send('Working on it...');

$sent->edit('All done!');

$sent->delete();
```

Editing replaces the whole message, so a card may become plain text or Markdown and vice versa. On a message returned by `sendAttachment`, that text is the caption; the file itself is never replaced. To change the file, delete the message and send it again. Slack never shows its "(edited)" label on messages posted by a bot, so a successful edit is only visible through the new content.

### Ephemeral Messages

The `sendEphemeral` method sends a message only the triggering user can see. On platforms without ephemeral messages, Converse falls back to a direct message automatically:

```php
$thread->sendEphemeral('Only you can see this.');
```

### Reactions and Typing Indicators

You may add a reaction to a sent message using the `addReaction` method on its `SentMessage` instance, which accepts a case of the `Emoji` enum or a raw emoji string. The `Emoji` enum translates each emoji into the format the platform expects:

```php
use Laravel\Converse\Enums\Emoji;

$sent->addReaction(Emoji::Rocket);
$sent->removeReaction(Emoji::Rocket);
```

Telegram lets a bot hold only one reaction on each message. Adding a reaction there replaces the bot's previous one, and removing a reaction clears the bot's reaction whichever emoji you pass.

The `updateStatus` method shows the platform's typing indicator while your bot prepares a reply, and `clearStatus` clears it again. You may also pass a short status describing the current step, which Slack and the terminal display:

```php
$thread->updateStatus();

$thread->updateStatus('Searching the docs...');

$thread->clearStatus();
```

### Thread Meta

Threads carry a durable meta store, allowing your bot to remember state between turns:

```php
$thread->putMeta('step', 'awaiting-order-number');

$step = $thread->meta('step');
$all = $thread->meta();

$thread->forgetMeta('step');
```

### Message History

The `messages` method returns the thread's transcript, preferring the platform's own history when the driver supports it and falling back to the messages Converse has stored:

```php
foreach ($thread->messages(limit: 20) as $message) {
    // ...
}
```

The `users` method returns the human participants of the thread, and the `attachments` method returns every stored attachment across the transcript.

### Channels

A channel is a `Thread` with no thread set. The `forChannel` method returns the parent channel of a thread, allowing you to post at the channel root, read channel metadata, and keep channel-level meta isolated from thread meta:

```php
$channel = $thread->forChannel();

$channel->send('Posted outside the thread.');
```

The `channel` method returns a `Channel` describing the platform's channel. The identifier is always known, while the name and the member count are read from the platform the first time you ask for one of them, and the lookup is remembered for the lifetime of that thread instance. Everything the platform could not tell you is `null`, including on connections that do not support channel metadata:

```php
$channel = $thread->channel();

$channel->id();
$channel->name();
$channel->memberCount();
$channel->isDirectMessage();
```

### Direct Messages

To open a direct message conversation with a user, invoke the `directMessage` method on the bot. It returns a `Thread` for the direct message conversation:

```php
Converse::bot('support')
    ->directMessage('slack', $userId)
    ->send('Your export is ready.');
```

### Capabilities

Not every platform supports every feature. Invoking an unsupported feature throws an `UnsupportedCapabilityException`; you may check first using the `supports` method with a case of the `Capability` enum:

```php
use Laravel\Converse\Enums\Capability;

if ($thread->supports(Capability::EditMessage)) {
    $sent->edit('Updated.');
}
```

### Mentioning Users

The `mention` method returns a `Markdown` fragment holding a user mention in the platform's syntax. When you embed it in a longer message, you should send that message as `Markdown` too:

```php
use Laravel\Converse\Markdown;

$thread->send(Markdown::make('Reviewed by '.$thread->mention($message->user())));
```

## Cards

Cards are portable, structured messages. You define a card once, and each driver renders it in the format of its platform. Slack receives Block Kit, and Telegram receives formatted text with an inline keyboard:

```php
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Text;

$thread->send(
    Card::make('Refund request')
        ->withSubtitle('Review required')
        ->withChildren(
            Text::make('**Order #1042** - $49.00 on the _Pro_ plan'),
            Fields::make(
                Field::make('Customer', 'Jane Doe'),
                Field::make('Amount', '$49.00'),
            ),
            Actions::make(
                Button::make('approve-refund')->withLabel('Approve')->withValue('1042')->primary(),
                Button::make('deny-refund')->withLabel('Deny')->danger(),
            ),
        )
        ->withFallback('Refund request for order #1042'),
);
```

The `withFallback` method defines the plain text used for notifications and on surfaces that cannot render the card.

### Card Elements

Cards are composed from elements in the `Laravel\Converse\Cards` namespace:

| Element | Description |
| --- | --- |
| `Text` | A Markdown text block |
| `Image` | An image with optional alt text |
| `Fields` / `Field` | A grid of label / value pairs |
| `Table` | A table with headers, rows, and an optional caption |
| `Section` | A group of nested elements |
| `Divider` | A horizontal separator |
| `Actions` | A row of buttons and selects |
| `Button` | An interactive button |
| `LinkButton` | A button that opens a URL |
| `Select` / `RadioSelect` | A menu of options |

### Buttons and Actions

Each `Button` carries an action ID and an optional value. When clicked, the button dispatches an [`Action` event](#actions) to your handler. Buttons may be styled using the `primary` and `danger` methods, and the `once` method disables a button after its first click:

```php
Button::make('approve-refund')
    ->withLabel('Approve')
    ->withValue('1042')
    ->once()
    ->primary();
```

### Action Callbacks

Instead of handling a button inside your bot, you may deliver the click to an external HTTP endpoint using the `withCallbackUrl` method. Converse dispatches a queued job that POSTs the action payload to the given URL:

```php
Button::make('approve-refund')
    ->withLabel('Approve')
    ->withCallbackUrl('https://example.com/webhooks/refunds');
```

A button may open a URL or deliver a callback, but not both.

### Raw Platform Payloads

When a platform offers functionality the portable card elements do not cover, the `withRaw` method attaches a platform-native payload for a single platform. Every other platform renders the portable card:

```php
Card::make('Release notes')
    ->withChildren(Text::make('Version 2.0 has shipped.'))
    ->withRaw('slack', ['blocks' => [
        ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '*Version 2.0* has shipped.']],
    ]]);
```

## Attachments

### Receiving Attachments

Files arriving on a message are downloaded once and staged on a filesystem disk before any handler runs. The message's `attachments` method returns an `Attachment` value object for each staged file:

```php
foreach ($message->attachments() as $attachment) {
    $attachment->name();
    $attachment->mimeType();
    $attachment->contents();

    $attachment->store('exports/'.$attachment->name());
}
```

The staging disk, size limits, and MIME type allow-list are configured under the `attachments` key of your `converse` configuration file. The staging disk should be private, since it holds files that your users uploaded. Files outside the allow-list or over the size limit are not staged. Instead, the message's `unavailableAttachments` method returns them, so your bot can tell the user why.

### Sending Attachments

To send a file, build an `Attachment` from a storage disk, a local path, a URL, or raw contents, then pass it to the `sendAttachment` method with an optional caption:

```php
use Laravel\Converse\Attachment;

$thread->sendAttachment(
    Attachment::fromStorage('reports/summary.pdf'),
    'This month\'s summary.',
);

$thread->sendAttachment(Attachment::fromContents($csv, 'export.csv', 'text/csv'));
```

## AI Agents

Converse integrates with [Laravel AI](https://github.com/laravel/ai) so a bot may be driven entirely by an AI agent. To get started, install the package:

```shell
composer require laravel/ai
```

### Agent-Driven Bots

Instead of writing handler methods, register an agent-driven bot using the `agent` method with any Laravel AI agent class:

```php
use App\Ai\Agents\SupportAgent;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->connection('slack', 'telegram');
```

The agent responds to mentions, direct messages, and messages in subscribed threads. While the agent works, Converse streams the platform's typing indicator, including the name of each tool the agent runs. By default, the bot automatically follows any thread it is mentioned in. You may opt out using the `unsubscribeMentions` method:

```php
Converse::agent('support', SupportAgent::class)
    ->connection('slack')
    ->unsubscribeMentions();
```

You may also resolve the agent per message using a closure, which receives the triggering `Message` and its `Thread`:

```php
Converse::agent('support', fn (Message $message) => $message->isDirectMessage()
    ? new ConciergeAgent
    : new SupportAgent
)->connection('slack');
```

### Overriding Agent Behavior

By default, the agent handles every event the bot receives. You may take over any specific behavior by registering an ordinary [handler class](#creating-handlers) alongside the agent using the `handler` method. Each [contract](#handler-contracts) the handler implements overrides that one behavior, while everything else still reaches the agent:

```php
use App\Ai\Agents\SupportAgent;
use App\Bots\SupportBot;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->handler(SupportBot::class)
    ->connection('slack');
```

For example, a handler implementing `HandlesCommands` and `HandlesActions` takes over slash commands and button clicks with deterministic code, while mentions, direct messages, and subscribed threads continue to be answered by the agent:

```php
namespace App\Bots;

use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\Contracts\HandlesActions;
use Laravel\Converse\Contracts\HandlesCommands;

class SupportBot implements HandlesActions, HandlesCommands
{
    public function handleCommand(Command $command): void
    {
        $command->thread()->send('Opening a ticket...');
    }

    public function handleAction(Action $action): void
    {
        $action->thread()->send('Ticket closed.');
    }
}
```

Implementing `HandlesDirectMessages` would likewise override how the bot responds to direct messages, leaving mentions to the agent. A `HandlesFallback` handler is the exception: it runs only when the agent does not handle the message. An agent-driven bot may register only one handler, and the handler may not itself be an agent.

### Conversation Memory

When the agent uses Laravel AI's `RemembersConversations` trait, Converse links each chat thread to one durable agent conversation. Follow-up messages in the same thread automatically continue that conversation, so the agent keeps its context across turns.

### Agent Tools

Agent-driven bots automatically expose a default set of thread-aware tools to the agent: reading message history, looking up users and channels, fetching attachments, adding reactions, and managing subscriptions. You may remove tools from the default set using the `withoutTools` method:

```php
use Laravel\Converse\Ai\Tools\Subscribe;
use Laravel\Converse\Ai\Tools\Unsubscribe;

Converse::agent('support', SupportAgent::class)
    ->connection('slack')
    ->withoutTools([Subscribe::class, Unsubscribe::class]);
```

Any agent, including an agent that is not registered as a Converse bot, may add Converse tools to its `tools` method using the `Converse::tools` method. The toolset may be narrowed to a category, and tools resolve to nothing when no thread is in scope:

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

### Agent Cards

The `cards` toolset lets the agent compose [cards](#cards) itself. It is not part of the default set, so opt in from your agent's `tools` method:

```php
use Laravel\Converse\Facades\Converse;

public function tools(): iterable
{
    return Converse::tools()->cards();
}
```

The `SendCard` tool posts a card to the active thread and `EditCard` replaces a message the bot already posted, so a progress message may become a table or a set of buttons once the work is done. The agent describes the card as a title, an optional subtitle and fallback, and a flat list of elements: `text`, `image`, `fields`, `table`, `divider`, and `actions`, which holds buttons, link buttons, selects, and radio selects. Each element and control maps onto the [card elements](#card-elements) above, and every validation rule those elements enforce is reported back to the agent so it can correct the card instead of failing the turn.

An agent may also hand a platform its native payload through the `raw_slack` and `raw_telegram` parameters, which accept the same JSON you would pass to the card's [`withRaw`](#raw-platform-payloads) method. Because these payloads bypass the portable elements, you may want to gate the tools behind an [approval](#tool-approvals):

```php
return Converse::tools()->cards()->requireApproval();
```

When a user clicks a button or picks an option on a card an agent-driven bot sent, the click returns to the agent as a new turn. The agent receives the control's action ID and value, plus the ID of the message the card was attached to, and continues the same conversation:

```
<action note="The user clicked a control on a card this bot sent.">
action_id: approve-refund
value: 1042
message_id: 1707.4821
</action>
```

Clicks reach the agent only when nothing else claims them: an [action callback](#action-callbacks) is delivered to its URL, and a `handleAction` method on the bot's [handler class](#agent-driven-bots) takes every click on that bot instead of the agent.

### Tool Approvals

When the agent requests a tool marked as requiring approval, Converse pauses the run and sends the user a card with **Approve** and **Reject** buttons. The decision resumes the agent's conversation exactly where it stopped. You may mark tools as requiring approval using the toolset's `requireApproval` method within your agent's `tools` method:

```php
use Laravel\Converse\Ai\Tools\SendMessage;
use Laravel\Converse\Facades\Converse;

public function tools(): iterable
{
    return Converse::tools()->messaging()->requireApproval(SendMessage::class);
}
```

Tool approval requires an agent with durable conversation memory. Pending approvals are stored on the thread in your database and expire after the `approval_ttl` configured in your `converse` configuration file.

The card lists each tool the agent wants to run, the arguments the tool would receive, and the reason that approval is required.

Each driver decides how an approval is presented. Slack, Telegram, and the terminal render that card and edit it with the decision, using the `RendersApprovalCards` trait. The base `Laravel\Converse\Drivers\Driver` presents nothing at all, so a platform without interactive messages may hand the pending approval to your application as structured data. A custom driver may adopt the trait, or override the `requestApproval` and `resolveApproval` methods to present the approval its own way:

```php
use Laravel\Converse\Approval;
use Laravel\Converse\ApprovalTool;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;

class WebDriver extends Driver
{
    public function requestApproval(Thread $thread, Approval $approval): SentMessage
    {
        $tools = $approval->tools()->map(fn (ApprovalTool $tool): array => $tool->toArray());

        // Present $approval->token() and $tools to the user...

        return new SentMessage($thread, 'approval-'.$approval->token());
    }

    /**
     * @param  array<string, bool>  $decisions
     */
    public function resolveApproval(Thread $thread, SentMessage $request, array $decisions): SentMessage
    {
        // Mark the request as approved or rejected...

        return $request;
    }
}
```

Decisions are keyed by the ID of the tool call they answer, matching `ApprovalTool::id()`, so a driver may resolve each pending call independently. `Approval::wasApproved` and `Approval::decisionSummary` read a decision map, and `Approval::decisions` builds one that answers every tool the same way.

Whichever driver is in use, requesting and resolving an approval dispatches the `ApprovalRequested` and `ApprovalResolved` events, so an application may audit or record every decision:

```php
use Laravel\Converse\Events\ApprovalResolved;

Event::listen(function (ApprovalResolved $event): void {
    Log::info('Tool request resolved.', [
        'thread' => $event->thread()->id(),
        'decisions' => $event->decisions(),
        'approved' => $event->isApproved(),
    ]);
});
```

The user's decision arrives as an [action](#actions) whose ID is `Approval::APPROVE_ACTION` or `Approval::REJECT_ACTION` and whose value is the approval's token:

```php
use Laravel\Converse\Approval;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\Facades\Converse;

Converse::incoming('support', new Action(
    thread: $thread,
    actionId: $request->boolean('approved') ? Approval::APPROVE_ACTION : Approval::REJECT_ACTION,
    user: new User($request->user()->id),
    value: $request->string('token'),
));
```

A platform with no controls at all needs none of this. While an approval is pending, a one-word reply such as `yes`, `ok`, `approve`, `no`, `cancel`, or `reject` resolves the approval instead of reaching the agent, provided that it comes from the user the approval was addressed to. Anything else is delivered to the agent as an ordinary turn, so the user may ask what a tool would do before deciding.

Handlers may request approvals of their own through the thread's `requestApproval` and `resolveApproval` methods:

```php
$approval = new Approval(Str::random(40), [new ApprovalTool('refund-1', 'refund', ['order' => 42])]);

$request = $thread->requestApproval($approval);

$thread->resolveApproval($request, $approval->decisions(approved: true));
```

### Steering

If a user sends another message while the agent is still responding, the in-flight run is interrupted and a new turn begins with the newest message. The earlier messages are not lost. The agent receives them in the context of the new turn.

### Scheduled Turns

A bot may drive its own turns on a cron through the Laravel scheduler. Define a schedule on an agent-driven bot using the `schedule` method with a prompt, give it one or more destinations via the `in` method, and pick any Laravel scheduler frequency:

```php
use App\Ai\Agents\SupportAgent;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->connection('slack')
    ->schedule('Summarize yesterday and flag anything unusual.')
    ->in('slack', '#general')
    ->weekdays()->dailyAt('09:00');
```

Each fire enqueues a job on your queue, so scheduled turns require your scheduler and a queue worker to be running. Runs never overlap, and the schedule appears in `schedule:list` as `converse:{bot}:{name}`.

A schedule takes the agent's own name by default, so the one above is named `support`. The name identifies the schedule on your queue and in the commands below, and a bot that defines more than one schedule must name each of them:

```php
->schedule('Summarize yesterday and flag anything unusual.', 'digest')
```

The `in` method accepts a canonical channel identifier, a `#channel` name, or an `@username`, and may be called once per destination. Each destination receives its own agent turn. Names resolve through the platform once and the answer is cached for a day. An `@username` destination opens a direct message with that person:

```php
->schedule('Nudge for a status update.', 'nudge')
    ->in('slack', '#incidents')
    ->in('slack', 'C0123ABC')
    ->in('slack', '@nuno')
```

On Telegram, a public group resolves from its `#name`, while private groups and direct messages must be addressed by chat ID. Telegram reveals a chat ID only after the bot has seen the chat, and Converse then stores it in the `converse_threads` table.

Two commands help while developing: `converse:schedule:list` lists every registered schedule with its destinations and next due date, and `converse:schedule:run {bot} {name}` fires one immediately.

## Custom Drivers

Additional platforms may be registered Socialite-style using the `extend` method, typically within the `boot` method of a service provider. The callback receives the connection's configuration array and returns an implementation of `Laravel\Converse\Contracts\Drivers\Driver`:

```php
use Laravel\Converse\Facades\Converse;

Converse::extend('discord', fn (array $config) => new DiscordDriver($config));
```

Then, reference the driver from a connection in your `converse` configuration file:

```php
'connections' => [
    'discord' => [
        'driver' => 'discord',
        'bot_token' => env('DISCORD_BOT_TOKEN'),
    ],
],
```

A driver implements only the capabilities its platform offers by adding interfaces from the `Laravel\Converse\Contracts\Drivers` namespace, such as `SupportsEditMessages` or `SupportsAddReactions`. The [`supports`](#capabilities) method and the agent toolset respect these interfaces automatically.

## Testing

The `Converse::fake` method swaps every connection for a fake driver that records outbound activity, allowing you to exercise a bot without contacting any platform. Inbound events may be pushed through the full routing pipeline using the `incoming` method:

```php
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

test('the bot replies to a mention', function () {
    $fake = Converse::fake();

    Converse::incoming('support', new Message(
        thread: new Thread('slack', 'C0123456789'),
        text: 'Hello @support',
        user: new User('U0000001', name: 'Jane'),
        sentAt: new DateTimeImmutable,
        isMention: true,
    ));

    $fake->assertSent('Hello, Jane!');
});
```

The fake provides several convenient assertion methods:

```php
$fake->assertSent('Deployment complete.');
$fake->assertSent(fn ($content, $thread) => $thread->channel()->id() === 'C0123456789');
$fake->assertNotSent('Deployment failed.');
$fake->assertNothingSent();
$fake->assertSentCount(2);
$fake->assertEdited('Deployment complete.');
$fake->assertDeleted('1700000000.000100');
$fake->assertReactionAdded(Emoji::Rocket);
$fake->assertReactionRemoved(Emoji::Eyes);
$fake->assertAttachmentSent('export.csv');
$fake->assertDirectMessageSent('slack', 'U0000001', 'Your export is ready.');
```

Sent messages, edits, deletions, reactions, and typing indicator calls are also available for direct inspection via the fake's `sent`, `edited`, `deleted`, `reactions`, `removedReactions`, and `statuses` methods.
