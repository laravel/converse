<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Chat Platform Connections
    |--------------------------------------------------------------------------
    |
    | Here you may define each and every chat platform connection the bots use.
    | A platform may be listed several times, each with its own credentials,
    | and "web" connections serve the chat from your application's pages.
    |
    | Supported drivers: "slack", "telegram", "github", "teams", "whatsapp", "web"
    |
    */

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
            'client_id' => env('GITHUB_CLIENT_ID'),
            'client_secret' => env('GITHUB_CLIENT_SECRET'),
        ],

        'teams' => [
            'driver' => 'teams',
            'client_id' => env('TEAMS_CLIENT_ID'),
            'client_secret' => env('TEAMS_CLIENT_SECRET'),
            'tenant_id' => env('TEAMS_TENANT_ID'),
        ],

        'whatsapp' => [
            'driver' => 'whatsapp',
            'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
            'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
            'business_account_id' => env('WHATSAPP_BUSINESS_ACCOUNT_ID'),
            'app_secret' => env('WHATSAPP_APP_SECRET'),
            'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
        ],

        'web' => [
            'driver' => 'web',
            'middleware' => ['web'],
            'guard' => env('CONVERSE_WEB_GUARD'),
            'guests' => env('CONVERSE_WEB_GUESTS', false),
            'transport' => env('CONVERSE_WEB_TRANSPORT', 'stream'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Cache Store
    |--------------------------------------------------------------------------
    |
    | This option controls the cache store that Converse uses to coordinate its
    | replies, such as locking each thread while a bot answers it. The store
    | must support atomic locks. If null, the default store will be used.
    |
    */

    'cache' => [
        'store' => env('CONVERSE_CACHE_STORE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Database Storage
    |--------------------------------------------------------------------------
    |
    | Converse keeps all threads and their message transcripts on this database
    | connection, and threads idle for "retention" days may be pruned. If it
    | is null, your application's default database connection will apply.
    |
    */

    'storage' => [
        'connection' => env('CONVERSE_DB_CONNECTION'),
        'retention' => env('CONVERSE_STORAGE_RETENTION', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue Connection
    |--------------------------------------------------------------------------
    |
    | Webhook requests are acknowledged immediately and the real work then runs
    | on your queue. Here you may choose both the queue connection and queue
    | name used for that work. When null, your own defaults will be used.
    |
    */

    'queue' => [
        'connection' => env('CONVERSE_QUEUE_CONNECTION'),
        'name' => env('CONVERSE_QUEUE_NAME'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Conversation Turns
    |--------------------------------------------------------------------------
    |
    | Each thread is answered by only one queued job at once, and the job waits
    | "debounce" seconds for further messages before its turn begins and may
    | then run for up to "timeout" seconds before Converse stops the job.
    |
    */

    'turns' => [
        'debounce' => env('CONVERSE_TURN_DEBOUNCE', 0),
        'timeout' => env('CONVERSE_TURN_TIMEOUT', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Inbound Attachments
    |--------------------------------------------------------------------------
    |
    | Files that arrive on messages are staged on this disk and path before any
    | handler runs. Keep the disk private, as these are your users' uploads.
    | Any files which fall outside the limits below will never be staged.
    |
    */

    'attachments' => [
        'disk' => env('CONVERSE_ATTACHMENTS_DISK', env('FILESYSTEM_DISK')),
        'path' => env('CONVERSE_ATTACHMENTS_PATH', 'converse/attachments'),
        'max_bytes' => env('CONVERSE_ATTACHMENTS_MAX_BYTES', 10485760),
        'max_files' => env('CONVERSE_ATTACHMENTS_MAX_FILES', 5),

        'mime_types' => [
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
            'application/pdf',
            'text/plain',
            'text/csv',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Action Callbacks
    |--------------------------------------------------------------------------
    |
    | Card buttons with a callback URL will deliver each click as a signed POST
    | request from your queue. This secret signs it, and "ttl" sets how many
    | seconds a button may be clicked before its stored callback expires.
    |
    */

    'callbacks' => [
        'signing_secret' => env('CONVERSE_CALLBACKS_SIGNING_SECRET', ''),
        'ttl' => env('CONVERSE_CALLBACKS_TTL', 2592000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Linked Accounts
    |--------------------------------------------------------------------------
    |
    | Chat users may link their platform account to a user in your application.
    | A link or code expires after "ttl" seconds, the link's routes use this
    | "middleware", and "redirect" is where the browser goes once linked.
    |
    */

    'accounts' => [
        'middleware' => ['web', 'auth'],
        'redirect' => env('CONVERSE_ACCOUNTS_REDIRECT', '/'),
        'ttl' => env('CONVERSE_ACCOUNTS_TTL', 900),
    ],

    /*
    |--------------------------------------------------------------------------
    | Bot Schedules
    |--------------------------------------------------------------------------
    |
    | Schedules registered on your bots are run by Laravel's own scheduler. You
    | may disable every schedule here, such as on your local machine, or set
    | the default timezone in which your bot schedules will be evaluated.
    |
    */

    'schedules' => [
        'enabled' => env('CONVERSE_SCHEDULES_ENABLED', true),
        'timezone' => env('CONVERSE_SCHEDULES_TIMEZONE'),
    ],

];
