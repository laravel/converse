---
name: converse-development
description: >-
  Laravel Converse chat bots on Slack, Telegram, GitHub, Microsoft Teams, WhatsApp, and the server side of the web chat. Use when work touches `routes/bot.php`, the `Converse` facade, a `Laravel\Converse` class, `config/converse.php`, or a `converse:*` or `make:bot` command, or when a Converse bot ignores messages, replies twice, or fails webhook verification.
@if ($assist->hasPackage('@laravel/converse-vue'))
  Also use when a Vue page renders a `Converse::chat()` payload or imports from `@laravel/converse-vue`.
@endif
@if ($assist->hasPackage('@laravel/converse-react'))
  Also use when a React page renders a `Converse::chat()` payload or imports from `@laravel/converse-react`.
@endif
  For an AI SDK agent that no bot answers through, use ai-sdk-development.
license: MIT
metadata:
  author: laravel
---
@verbatim

# Converse development

Laravel Converse runs one bot across Slack, Telegram, GitHub, Microsoft Teams, WhatsApp, and the application's own web pages. Either a Laravel AI SDK agent or a handler class answers each bot. Converse owns the webhooks, threads, message formats, and queued turns. A turn is one run of the bot over the new messages in a thread, and Converse runs one turn per thread at a time.

## Find a feature's documentation

This skill ships with the installed Converse release. Every feature, class, and command it names exists in that release. To read the full API of a feature, run `search-docs` with one of the section headings listed after it. If `search-docs` returns nothing about Converse, read the same section in `vendor/laravel/converse/README.md`, or in `README.md` inside the Converse repository. Read the whole section that the change touches, since the warnings and platform differences sit next to the examples.

Converse documents these features:

- Install Converse and configure connections, webhook URLs, the queue, rate limits, the database, and the cache: "Installation", "Configuration", "Webhooks", "Queues", "Rate Limits", "Database and Cache"
- Connect Slack, Telegram, and GitHub, and learn how each one differs: "Slack", "Telegram", "GitHub", "Creating a GitHub App", "GitHub Platform Differences"
- Register bots, chat with them in the terminal, debounce bursts, and filter events with middleware: "Defining Bots", "Chatting From the Terminal", "Debouncing Messages", "Middleware"
- Answer with a Laravel AI SDK agent, give it thread tools, require tool approval, and start turns on a schedule or from code: "Agent Bots", "Agent Tools", "Using the Current Thread in Tools", "Tool Approvals", "Scheduled Turns", "Prompting Agents"
- Answer with handler classes, read bot events, link platform accounts to application users, subscribe to threads, read batched messages, and mix handlers with agents: "Creating Handlers", "Bot Events", "Linking Platform Accounts", "Requiring Linked Accounts", "Linking Accounts From Your Application", "Subscriptions", "Batched Messages", "Combining Agents and Handlers"
- Send, edit, delete, and react to messages, show typing, store thread state, read history, reach channels and direct messages, and check platform support: "Sending Messages", "Editing, Deleting, and Reacting", "Typing Indicators", "Thread Metadata", "Message History", "Channels and Direct Messages", "Capabilities"
- Send cards with buttons, menus, and links, forward clicks to another application, and send raw platform payloads: "Cards", "Handling Button Clicks", "Menus", "Link Buttons", "Raw Platform Payloads"
- Receive and send files: "Attachments"
- Serve a chat in the application's own pages: "Rendering the Chat", "Running Web Turns", "Streaming and Polling", "Limiting Turns", "Paginating Messages", "Starting New Threads", "Approving Tools in the Browser", "Identifying Web Users", "Allowing Guests"
- Add a platform, prune old threads, and fake Converse in tests: "Custom Drivers", "Pruning Threads", "Testing", "Testing Web Chats"

The source in `vendor/laravel/converse/src` holds the exact signatures. Handler contracts live in `Contracts`, driver capability interfaces in `Contracts/Drivers`, events in `BotEvents`, card elements in `Cards`, and the `Capability` and `Emoji` enums in `Enums`. A Converse agent is a Laravel AI SDK agent, so use the `ai-sdk-development` skill for the agent class itself.

## Pick the entry point

Each kind of work has one entry point:

- Answer open-ended conversation with an LLM → agent bot: `Converse::agent('name', Agent::class)`
- Answer predictable commands, buttons, or replies → handler bot: `Converse::bot('name', Handler::class)` with `Handles*` contracts
- Handle slash commands or button clicks in code on an agent bot → `Converse::agent(...)->handler(Handler::class)`
- Drop or change events before the bot sees them → bot middleware from `make:bot-middleware`
- Post from a job, listener, or controller → `Converse::bot('name')->thread($connection, $channel, $threadId)`
- Start an agent turn from an application event → `->thread(...)->prompt('...', key: '...')`
- Run an agent turn on a schedule → `->schedule('prompt', 'name')->in($connection, '#channel')` and a frequency method
- Act on the current thread from an agent tool → resolve `Laravel\Converse\ThreadContext` and call `thread()`
- Serve a chat in the application's own pages → the `web` connection and `Converse::chat()`, then `references/chat-page.md` for the page
- Support a platform that Converse does not ship → `Converse::extend()` and a class that extends `Laravel\Converse\Drivers\Driver`

## Register, answer, and test a bot

`php artisan converse:install` publishes `config/converse.php`, `routes/bot.php`, and the migrations, and registers an `assistant` agent bot. Register bots in `routes/bot.php`. A bot receives webhooks only on the connections it names:

```php
use App\Ai\Agents\SupportAgent;
use App\Bots\DeployBot;
use Laravel\Converse\Facades\Converse;

Converse::agent('support', SupportAgent::class)
    ->connection('slack', 'telegram');

Converse::bot('deploy', DeployBot::class)
    ->connection('slack');
```

A handler implements one contract for each event it answers. Each method receives a bot event, and the event's `thread()` sends the reply:

```php
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\HandlesMentions;

class DeployBot implements HandlesMentions
{
    public function handleMention(Message $message): void
    {
        $message->thread()->send('Deploying...');
    }
}
```

A test fakes outbound calls and sends a normalized event to the bot:

```php
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

$fake = Converse::fake();

Converse::incoming('deploy', Message::make(
    new Thread('slack', 'C0123456789'),
    'Hello @deploy',
    new User('U0000001', name: 'Jane'),
    now()->toDateTimeImmutable(),
)->withMention());

$fake->assertSent('Deploying...');
```

## Build the chat page

Read `references/chat-page.md` before you change a chat page or a client of the `web` connection.

## Artisan commands

- `make:bot` creates a handler in `app/Bots`, or with `--agent`, an agent that already uses `RemembersConversations`.
- `make:bot-middleware` creates bot middleware in `app/Bots/Middleware`.
- `converse:chat` chats with a bot in the terminal, with no platform, deployment, or queue worker.
- `converse:list` lists the registered bots and their connections.
- `converse:schedule:list` and `converse:schedule:run` list scheduled turns and dispatch one now.
- `converse:setup {connection?}` connects a chat platform to one of your bots. Pass `--bot` to choose the bot that answers on the connection.

## Keep delivery working

- Webhooks and web turns run on the queue, so a deployed bot answers only while a queue worker runs. When a bot ignores messages, check the worker first.
- Converse answers a platform's webhook with `404` until the bot is registered on that connection. Register the bot before you configure Slack, Telegram, GitHub, Microsoft Teams, or WhatsApp.
- Keep `CONVERSE_TURN_TIMEOUT`, which also limits web turns unless a `web` connection sets its own `run_timeout`, below the queue connection's `retry_after`.
- Use a cache store with atomic locks, shared by every server that runs a worker.
- Converse limits each web user to 10 turns a minute with each bot through the `converse-send` rate limiter, guests on one IP to 30 a minute together, and each user to 3 running turns through the `web` connection's `concurrent_turns` option. Change those limits instead of adding `throttle` to the `web` connection's `middleware`, which would also limit streams and cancels.
- A queued turn may run again after a failure. Make external side effects in handlers and tools idempotent, and pass a `key` to `prompt()` from code that may run twice.
- A rate limit wait longer than the `turns.rate_limit_wait` option (5 seconds by default) sends the turn back onto the queue, and its handler runs again from the start. Outside a turn, catch `RateLimitedException` and release the job for `retryAfter()` seconds.
- Schedule `model:prune` with `--model` naming `Laravel\Converse\Models\ThreadEvent` and `Laravel\Converse\Models\Thread`, since the command finds only models in `app/Models`.

## Route each event to one owner

- Agent bots do not answer slash commands. Attach a handler that implements `HandlesCommands` through `handler()`.
- A handler attached through `handler()` takes the events its contracts cover. Once it implements `HandlesMessages`, the agent answers only button clicks and scheduled or prompted turns.
- Messages that arrive during a turn reach the next turn together. A handler receives the newest message, `$message->others()` returns the rest, and `$message->batch()` returns all of them. Read the whole batch so the bot answers everything the user said.
- Middleware also runs for scheduled and prompted turns, whose user is anonymous. Let those turns through with `$message->isScheduled()`.
- Expired callback buttons reach `handleAction` as ordinary actions. Return early from `handleAction` for action IDs the handler does not own.

## Give agents their user and memory

- Give an agent on the `web` connection, or any agent that uses tool approvals, the AI SDK's `RemembersConversations` trait.
- No user is signed in while a turn runs, so `auth()->user()` returns `null` in agents and tools. Accept `?User $participant` in the `Converse::agent()` closure and pass it into the agent. `$participant` is `null` for guests and on other connections, except `converse:chat --user`.
- On Slack, Telegram, and GitHub, `$message->account()` returns the application user who linked that platform account. Add `RequireLinkedAccount` middleware to answer only linked users, and register `Converse::linkAccountView()` for the confirmation page. The middleware sends the link privately on Slack and Telegram and posts a GitHub sign-in link on GitHub; show `Converse::linkCode()` codes only to the signed-in user.

## Send content every platform can show

- Cards and their elements are immutable. Chain `with*`, `primary`, and similar methods, or assign the result.
- GitHub escapes a plain string. To format text or mention a user, send `Markdown::make(...)`.
- Platforms support different features. Before you edit, delete, react, send an attachment, or send an ephemeral or direct message, check `$thread->supports(Capability::...)`, or catch `UnsupportedCapabilityException`.
- A `Button` with `withCallbackUrl()` requires `CONVERSE_CALLBACKS_SIGNING_SECRET`.

## Verify the change

1. Run `php artisan converse:list`. Confirm that each bot names every connection its events and outbound calls use.
2. Chat with the bot through `php artisan converse:chat {bot}`. If the bot handles slash commands or bursts of messages, send those too.
3. Write a `Converse::fake()` test for each changed routing branch. For an agent bot, fake the agent first, such as `SupportAgent::fake(['...'])`. For a card, dispatch an `Action` for each button the handler answers. Give the tests the `RefreshDatabase` trait and the `sync` queue driver.
4. For a web chat, post to `/converse/{bot}/web` as a signed-in user, assert `202`, and read the transcript from `Converse::chat($bot)->toArray()['messages']`.
5. For webhook signatures, payload parsing, or a custom driver, test through the HTTP route or the driver itself. `Converse::fake()` skips verification and parsing, and it reports every capability as supported.
6. Run the application's full test suite.

A fake's string assertions match substrings, and they match cards by fallback text. To check exact content or the target thread, pass a closure.

The change is verified when every changed routing branch, platform fallback, and web response status has a passing test at the boundary that owns it.
@endverbatim
