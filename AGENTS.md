# Laravel Converse

This repository is `laravel/converse`, a first-party Laravel package for building chat bots on Slack, Telegram, GitHub, and the web, with Socialite-style extensible drivers and `laravel/ai` agent support. Keep it focused, idiomatic, and easy for Laravel developers to install, test, and maintain.

## Package Conventions

- Use Laravel-native package APIs and the existing service provider shape before adding abstractions.
- Package name is `laravel/converse`, namespace `Laravel\Converse`, config file `config/converse.php`, publish tags `converse-*`, env prefix per platform (`SLACK_*`, `TELEGRAM_*`, `GITHUB_*`, `CONVERSE_*`).
- Every class under `Laravel\Converse` declares `declare(strict_types=1)` and carries native parameter, return, and property types. Type coverage is gated at 100%.
- No class under `src/` declares a public property. State is always `protected` and reached through methods: plain noun readers (`$message->text()`), `is`/`has` prefixes for booleans (`$button->isOnce()`), and `with*` for fluent derivations whose name a reader already owns (`$card->withSubtitle('...')`). Values and builders are immutable: anything that reads as a setter (`with*`, `add`, `row`, `option`, `once`, `primary`) returns a new instance and leaves the receiver untouched, so a derivation must be assigned or chained to be seen. The bot registry is the exception — `Bot`, `Schedule`, and `ConverseFake` are registered instances configured in place. The only exceptions to the property rule are properties a framework reads by name — a queued job's `$timeout` and `AgentParticipant::$id`, which Laravel AI resolves a conversation participant through — plus whatever Laravel base classes and traits declare. Test fixtures under `tests/` and the workbench app are exempt; their public static spies stay as they are.
- Nothing is `final` or `readonly` — not classes, methods, properties, or promoted constructor parameters — and `new self` is never used. Instantiate with `new static` so consumers can extend and override; PHPStan's `new.static` identifier is ignored in `phpstan.neon.dist`.
- `self` never appears where `static` can: constant and method access (`static::PREFIX`, `static::escape(...)`), return types (`: static`, `: ?static`), `instanceof static`, and docblock types (`array<int, static>`). `self` remains only where `static` is illegal or the tooling rejects it — constant expressions such as parameter defaults, parameter and property types (`static` is return-only in PHP), calls to `private static` methods (Rector's `ConvertStaticToSelfRector`), and enums, which are implicitly final (Pint's `self_static_accessor`).
- No unnecessary comments. Code is self-documenting; a comment states only a non-obvious constraint the code cannot show, and never spans more than one line. Docblocks carry type annotations (`@param`, `@return`, `@var`, `@method`) only — no prose descriptions. Laravel's cascading section banners in `config/` are the one exception.
- Never call `env()` outside `config/`. Read configuration through `config('converse.*')` after `mergeConfigFrom`.
- Durable state (threads, the full message transcript, subscriptions, thread meta, the agent-only `agent_conversation_id` and `pending_approvals` columns on the thread row, web runs and their events) lives in the database via migrations the user publishes with the `converse-migrations` tag, plus the `converse-web-migrations` tag for the web-only runs, their events, and the thread's `last_event_sequence` column, and the `converse-account-migrations` tag for linked platform accounts; the package never loads or runs them itself. The cache holds coordination and expiring values: locks, dedupe markers, scheduling flags, the steer flag, action callbacks, pending account links and link codes, the Telegram listener offset, and the GitHub installation ids, installation access tokens, account ids, and app login, and the Slack workspace of each channel once a token resolver is registered.
- An agent conversation is linked to its Converse thread through `agent_conversation_id`. Webhook turns (start, continuation, approval resume) run as `AgentParticipant` keyed by the thread row id, so each stored conversation and message carries the thread as its participant; web turns run as the user `Converse::resolveUsersUsing` resolves (by default the signed-in user on the connection's `guard`), who owns the web thread, or as `AgentParticipant` when none is resolved and guests are allowed (the bot's `allowGuests()`, otherwise the connection's `guests` option), leaving the thread to the visitor's session. Terminal turns run like webhook turns, except that `converse:chat --user` runs them as that user, retrieved through the bot's web connection guard and the resolver and supplied by the driver through `SuppliesParticipant`.
- Webhooks acknowledge fast; work happens in the queued `HandleInboundEvent` job, and web turns run in `RunWebTurn`. Nothing a webhook driver receives is discarded (the web driver answers a busy thread with a 409 the browser rejoins): a message arriving for a busy bot and thread is collected into the next turn, the newest message drives it, the rest reach the handler through `$message->others()` (or the whole turn via `$message->batch()`), and in-flight agent runs are steered.
- Add only the files and dependencies needed for the behavior being implemented.
- Keep tests focused on observable behavior through public APIs, service provider wiring, commands, routes, and published resources.

## Support Matrix

PHP `^8.4`, Laravel `^13.0`, Testbench `^11.0`. CI additionally runs PHP 8.5 and both `prefer-lowest` and `prefer-stable` dependency lanes.

## Quick Commands

- Full validation: `composer test`
- Lint check: `composer test:lint` (fix with `composer lint`)
- Static analysis: `composer test:types`
- Type coverage: `composer test:type-coverage`
- Pest tests: `composer test:unit`
- Workbench build: `composer build`
- Workbench server: `composer serve` (the demo bot is registered in `workbench/routes/bot.php`; expose it through a tunnel to receive Telegram webhooks)
- JS packages (`packages/converse`, `packages/vue`, `packages/react`, a pnpm workspace): `pnpm test`, `pnpm build`, `pnpm typecheck`, `pnpm lint`, `pnpm format`. The toolchain is oxlint and oxfmt, never ESLint or Prettier.
