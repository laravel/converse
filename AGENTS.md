# Laravel Converse

This is `laravel/converse`, a Laravel 13 package for Slack and Telegram bots. It has optional `laravel/ai` agent support.

## Architecture

- `ConverseServiceProvider` merges `config/converse.php`, loads application bot declarations from `routes/bot.php`, registers `GET|POST /converse/{bot}/{connection}`, and publishes both files under `converse-config` and `converse-bots`.
- Webhooks verify and acknowledge before dispatching `HandleInboundEvent`; messages are deduplicated and serialized per bot and thread by `ConcurrencyManager`. Pending messages are collected into a turn opened through `ProcessPendingMessages`, which routes the newest message, passes the ones it superseded to the handler as `$message->skipped`, and steers agent runs by flagging the thread so `AgentRunner` throws `SteeredException` and the batch is re-routed. Before opening a turn, `ProcessPendingMessages` compares the thread's `arrival` marker against its `scheduled` marker and re-queues itself for `SETTLE_SECONDS` while a burst is still landing, bounded by `SETTLE_LIMIT`; this yields the worker so inbound events are not starved behind the turn. Do not move handler work into the HTTP request path.
- Durable state — threads, the full message transcript, subscriptions, thread meta, and the agent-only `agent_conversation_id` and `pending_approvals` columns on the thread row — lives in the database through the `ConversationStore` contract and the `Laravel\Converse\Models` Eloquent models, with migrations the user publishes via the `converse-migrations` tag (the package never loads or runs them itself). The cache holds coordination and expiring values: locks, deduplication markers, scheduling flags, the steer flag, action callbacks, and the Telegram listener offset.
- Platform features are capability contracts under `src/Contracts/Drivers`; preserve capability checks rather than branching on platform names.
- `laravel/ai` is optional for consumers despite being installed in development.

## Constraints

- Support PHP `^8.4`, Laravel `^13.0`, and Testbench `^11.0`; the test matrix covers PHP 8.4/8.5 with `prefer-lowest` and `prefer-stable` dependencies.
- Every class under `Laravel\Converse` must declare strict types. Type coverage is gated at 100%.
- Do not mark classes `final`.
- Never call `env()` outside `config/`; package code reads `config('converse.*')` after configuration is merged.
- Keep code self-documenting. Comments state only non-obvious constraints and stay one line; docblocks contain type annotations only. Laravel's cascading banners in `config/` are the exception.
- Test observable behavior through public APIs, provider wiring, commands, routes, and published resources.

## Verification

- Full validation is `composer test`; it runs `test:lint`, `test:types`, `test:type-coverage`, then `test:unit` in that order.
- Run one file with `vendor/bin/pest tests/Feature/WebhookTest.php`; filter while iterating with `composer test:unit -- --filter Webhook`.
- Fix code style with `composer lint` (Rector then Pint); check it without changes using `composer test:lint`.
- The Pest suite randomizes execution and fails on warnings, risky tests, or unexpected output.
- Build the Testbench workbench with `composer build`; `composer serve` builds it first. The demo bot is registered in `workbench/routes/bot.php` and receives platform webhooks through a tunnel.

## API Inspiration

- When exploring a feature or API idea, first compare the [Chat SDK docs](https://chat-sdk.dev/docs) and [source](https://github.com/vercel/chat) with the [Channels SDK docs](https://docs.copilotkit.ai/channels) and [source](https://github.com/CopilotKit/channels-sdk). Use them as inspiration for normalized events, threads, adapters, capabilities, cards, streaming, state, and agent integration; adapt ideas to Laravel conventions and this package's existing API rather than copying their TypeScript runtime architecture.
