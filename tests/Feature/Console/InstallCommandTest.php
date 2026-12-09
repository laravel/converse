<?php

declare(strict_types=1);

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Converse\Tests\Fixtures\UsesOwnApplicationSkeleton;

pest()->use(UsesOwnApplicationSkeleton::class);

beforeAll(fn () => static::copyApplicationSkeleton());

afterAll(fn () => static::removeApplicationSkeleton());

beforeEach(function (): void {
    expect(base_path())->toBe(static::applicationBasePath());

    File::put(base_path('routes/web.php'), "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n");

    Schema::dropIfExists('agent_conversations');

    Process::fake();
});

afterEach(function (): void {
    File::delete([
        base_path('routes/web.php'),
        base_path('routes/bot.php'),
        base_path('package.json'),
        base_path('pnpm-lock.yaml'),
        base_path('yarn.lock'),
        base_path('bun.lock'),
        base_path('package-lock.json'),
        config_path('converse.php'),
        ...File::glob(database_path('migrations/*_create_converse_tables.php')),
        ...File::glob(database_path('migrations/*_create_converse_web_tables.php')),
        ...File::glob(database_path('migrations/*_create_agent_conversations_table.php')),
    ]);

    File::deleteDirectory(app_path('Ai'));
    File::deleteDirectory(resource_path('js'));
});

function packageJson(array $dependencies, array $devDependencies = []): void
{
    File::put(base_path('package.json'), json_encode(['dependencies' => $dependencies, 'devDependencies' => $devDependencies]));
}

function install(bool $node = true): void
{
    test()->artisan('converse:install')
        ->expectsConfirmation('Do you plan to use Converse to build a web chat with Vue or React?', 'yes')
        ->expectsConfirmation('Would you like to install and build the Node dependencies?', $node ? 'yes' : 'no')
        ->expectsConfirmation('Would you like to run the database migrations now?', 'no')
        ->assertSuccessful();
}

it('publishes Converse, registers an assistant agent on the web connection and scaffolds an Inertia Vue page', function (): void {
    packageJson(['vue' => '^3.5', '@inertiajs/vue3' => '^2.0']);
    File::put(base_path('pnpm-lock.yaml'), '');

    install();

    expect(File::exists(config_path('converse.php')))->toBeTrue()
        ->and(File::glob(database_path('migrations/*_create_converse_tables.php')))->not->toBeEmpty()
        ->and(File::glob(database_path('migrations/*_create_converse_web_tables.php')))->toHaveCount(1)
        ->and(File::get(File::glob(database_path('migrations/*_create_agent_conversations_table.php'))[0]))
        ->toBe(File::get(File::glob(__DIR__.'/../../../vendor/laravel/ai/database/migrations/*_create_agent_conversations_table.php')[0]))
        ->and(File::exists(config_path('ai.php')))->toBeFalse()
        ->and(File::isDirectory(base_path('stubs')))->toBeFalse()
        ->and(File::get(app_path('Ai/Agents/Assistant.php')))->toContain('class Assistant implements Agent, Conversational, HasTools')
        ->and(File::get(app_path('Ai/Agents/Assistant.php')))->toContain('use Promptable, RemembersConversations;')
        ->and(File::get(base_path('routes/bot.php')))->toBe(<<<'PHP'
            <?php

            use App\Ai\Agents\Assistant;
            use Laravel\Converse\Facades\Converse;

            Converse::agent('assistant', Assistant::class)
                ->connections([
                    'web',
                    // 'slack',
                    // 'telegram',
                    // 'teams',
                    // 'whatsapp',
                ]);

            PHP)
        ->and(File::get(resource_path('js/pages/Chat.vue')))->toContain("from '@laravel/converse-vue'")
        ->and(str_replace("\r\n", "\n", File::get(resource_path('js/pages/Chat.vue'))))->toContain("<Chat\n        :chat")
        ->and(str_replace("\r\n", "\n", File::get(base_path('routes/web.php'))))
        ->toStartWith("<?php\n\nuse Illuminate\\Http\\Request;\nuse Illuminate\\Support\\Facades\\Route;\nuse Inertia\\Inertia;\nuse Laravel\\Converse\\Facades\\Converse;\n\nRoute::get('chat', function (Request \$request) {")
        ->toContain("Inertia::render('Chat'")
        ->toContain("Converse::chat('assistant', new: \$request->session()->has('new_conversation'))")
        ->toContain("})->middleware(['auth', 'verified'])->name('chat');")
        ->toEndWith(<<<'PHP'
            Route::post('chat/new', function () {
                return to_route('chat')->with('new_conversation', true);
            })->middleware(['auth', 'verified'])->name('chat.new');

            PHP);

    Process::assertRan(fn (PendingProcess $process): bool => $process->command === 'pnpm add @laravel/converse-vue --ignore-scripts && pnpm run build');
});

it('scaffolds an Inertia React page with the package manager the lock file names', function (string $lockFile, string $command): void {
    packageJson(['react' => '^19.0', '@inertiajs/react' => '^2.0']);
    File::put(base_path($lockFile), '');

    install();

    expect(File::get(resource_path('js/pages/chat.tsx')))->toContain("from '@laravel/converse-react'")
        ->and(File::get(base_path('routes/web.php')))->toContain("Inertia::render('chat'");

    Process::assertRan(fn (PendingProcess $process): bool => $process->command === $command);
})->with([
    'yarn' => ['yarn.lock', 'yarn add @laravel/converse-react --ignore-scripts && yarn run build'],
    'bun' => ['bun.lock', 'bun add @laravel/converse-react --ignore-scripts && bun run build'],
    'npm' => ['package-lock.json', 'npm install @laravel/converse-react --ignore-scripts && npm run build'],
]);

it('scaffolds for the framework Inertia runs on when the application depends on both', function (): void {
    packageJson(['react' => '^19.0', '@inertiajs/react' => '^2.0'], ['vue' => '^3.5']);

    install(node: false);

    expect(File::exists(resource_path('js/pages/chat.tsx')))->toBeTrue()
        ->and(File::exists(resource_path('js/components/Chat.vue')))->toBeFalse();
});

it('imports the bot into a routes file without imports', function (): void {
    File::put(base_path('routes/bot.php'), "<?php\n");

    $this->artisan('converse:install', ['--without-migration-prompt' => true])
        ->expectsConfirmation('Do you plan to use Converse to build a web chat with Vue or React?', 'yes')
        ->assertSuccessful();

    expect(File::get(base_path('routes/bot.php')))->toBe(<<<'PHP'
        <?php

        use App\Ai\Agents\Assistant;
        use Laravel\Converse\Facades\Converse;

        Converse::agent('assistant', Assistant::class)
            ->connections([
                'web',
                // 'slack',
                // 'telegram',
                // 'teams',
                // 'whatsapp',
            ]);

        PHP);
});

it('tells the developer how to reach the chat page', function (): void {
    packageJson(['react' => '^19.0', '@inertiajs/react' => '^2.0']);

    $this->artisan('converse:install', ['--without-node' => true, '--without-migration-prompt' => true])
        ->expectsConfirmation('Do you plan to use Converse to build a web chat with Vue or React?', 'yes')
        ->expectsOutputToContain('Visit [/chat], or link it from your navigation.')
        ->assertSuccessful();
});

it('warns when the queue would retry a web turn while it runs', function (): void {
    config()->set('queue.default', 'database');
    config()->set('queue.connections.database.retry_after', 45);

    $this->artisan('converse:install', ['--without-migration-prompt' => true])
        ->expectsConfirmation('Do you plan to use Converse to build a web chat with Vue or React?', 'yes')
        ->expectsOutputToContain('Queue connection [database] retries jobs after [45] seconds')
        ->assertSuccessful();
});

it('does not warn when the queue outlasts a web turn', function (): void {
    config()->set('queue.default', 'database');
    config()->set('queue.connections.database.retry_after', 90);

    $this->artisan('converse:install', ['--without-migration-prompt' => true])
        ->expectsConfirmation('Do you plan to use Converse to build a web chat with Vue or React?', 'yes')
        ->doesntExpectOutputToContain('retries jobs after')
        ->assertSuccessful();
});

it('says how to configure the default AI provider when it has no API key', function (): void {
    config()->set('ai.default', 'openai');
    config()->set('ai.providers.openai.key');

    $this->artisan('converse:install', ['--without-web' => true, '--without-migration-prompt' => true])
        ->expectsOutputToContain('Converse is installed. Next, configure an AI provider so the [assistant] bot can reply. Your default provider is [openai], but you may use any provider the AI SDK supports: https://laravel.com/docs/ai-sdk#configuration')
        ->assertSuccessful();
});

it('does not mention the AI provider when it has an API key', function (string $provider, string $key): void {
    config()->set('ai.default', $provider);
    config()->set("ai.providers.{$provider}.key", $key);

    $this->artisan('converse:install', ['--without-web' => true, '--without-migration-prompt' => true])
        ->doesntExpectOutputToContain('configure an AI provider')
        ->assertSuccessful();
})->with([
    'anthropic' => ['anthropic', 'sk-ant-test'],
    'ollama' => ['ollama', ''],
]);

it('leaves an assistant bot registered elsewhere alone and says how to bind it to the web', function (): void {
    File::put(base_path('routes/bot.php'), "<?php\n\nConverse::bot('assistant', SupportBot::class)->connection('slack');\n");

    $this->artisan('converse:install', ['--without-migration-prompt' => true])
        ->expectsConfirmation('Do you plan to use Converse to build a web chat with Vue or React?', 'yes')
        ->expectsOutputToContain("Bind it to the web connection with ->connection('web')")
        ->assertSuccessful();

    expect(File::get(base_path('routes/bot.php')))->not->toContain("connection('web')");
});

it('leaves an assistant bot registered elsewhere alone without the web chat', function (): void {
    File::put(base_path('routes/bot.php'), "<?php\n\nConverse::bot('assistant', SupportBot::class)->connection('slack');\n");

    $this->artisan('converse:install', ['--without-web' => true, '--without-migration-prompt' => true])
        ->expectsOutputToContain('An [assistant] bot is already registered in [routes/bot.php].')
        ->doesntExpectOutputToContain('Bind it to the web connection')
        ->assertSuccessful();

    expect(File::get(base_path('routes/bot.php')))->toBe("<?php\n\nConverse::bot('assistant', SupportBot::class)->connection('slack');\n");
});

it('adds its route next to another chat route', function (): void {
    packageJson(['vue' => '^3.5', '@inertiajs/vue3' => '^2.0']);
    File::append(base_path('routes/web.php'), "\nRoute::get('support', fn () => Converse::chat('support'));\n");

    install(node: false);

    expect(File::get(base_path('routes/web.php')))->toContain("Converse::chat('assistant'");
});

it('publishes no page and says how to render the chat when the application does not use Inertia', function (string $framework, array $dependencies): void {
    packageJson([], $dependencies);

    $this->artisan('converse:install')
        ->expectsConfirmation('Do you plan to use Converse to build a web chat with Vue or React?', 'yes')
        ->expectsOutputToContain("No Inertia adapter was found in [package.json], so no chat page was published. Install [@laravel/converse-{$framework}] and render its <Chat> component with the payload of Converse::chat('assistant').")
        ->expectsConfirmation('Would you like to run the database migrations now?', 'no')
        ->assertSuccessful();

    expect(File::isDirectory(resource_path('js')))->toBeFalse()
        ->and(File::get(base_path('routes/web.php')))->not->toContain('Converse::chat(');

    Process::assertNothingRan();
})->with([
    'vue' => ['vue', ['vue' => '^3.5']],
    'react' => ['react', ['react' => '^19.0']],
]);

it('publishes no page when the application uses neither Vue nor React', function (): void {
    $this->artisan('converse:install')
        ->expectsConfirmation('Do you plan to use Converse to build a web chat with Vue or React?', 'yes')
        ->expectsOutputToContain('No Vue or React dependency was found')
        ->expectsConfirmation('Would you like to run the database migrations now?', 'no')
        ->assertSuccessful();

    expect(File::isDirectory(resource_path('js')))->toBeFalse();
});

it('leaves an existing page, bot and routes alone when run again', function (): void {
    packageJson(['vue' => '^3.5', '@inertiajs/vue3' => '^2.0']);

    install(node: false);

    File::put(resource_path('js/pages/Chat.vue'), 'customised');
    $this->travel(5)->seconds();

    $this->artisan('converse:install')
        ->expectsConfirmation('Do you plan to use Converse to build a web chat with Vue or React?', 'yes')
        ->expectsOutputToContain('A chat page already exists')
        ->expectsOutputToContain('The [assistant] bot is already registered in [routes/bot.php].')
        ->expectsOutputToContain('The [/chat] routes are already in [routes/web.php].')
        ->expectsConfirmation('Would you like to install and build the Node dependencies?', 'no')
        ->expectsConfirmation('Would you like to run the database migrations now?', 'no')
        ->assertSuccessful();

    expect(File::get(resource_path('js/pages/Chat.vue')))->toBe('customised')
        ->and(File::glob(database_path('migrations/*_create_converse_tables.php')))->toHaveCount(1)
        ->and(File::glob(database_path('migrations/*_create_agent_conversations_table.php')))->toHaveCount(1)
        ->and(substr_count(File::get(base_path('routes/bot.php')), "'assistant'"))->toBe(1)
        ->and(substr_count(File::get(base_path('routes/web.php')), 'Converse::chat('))->toBe(1)
        ->and(substr_count(File::get(base_path('routes/web.php')), "Route::post('chat/new'"))->toBe(1);
});

it('leaves a chat route without its new conversation route alone and says what to add', function (): void {
    packageJson(['vue' => '^3.5', '@inertiajs/vue3' => '^2.0']);
    File::append(base_path('routes/web.php'), "\nRoute::get('chat', fn () => Converse::chat('assistant'));\n");

    $this->artisan('converse:install', ['--without-node' => true, '--without-migration-prompt' => true])
        ->expectsConfirmation('Do you plan to use Converse to build a web chat with Vue or React?', 'yes')
        ->expectsOutputToContain('Add both [GET /chat] and [POST /chat/new] as the Converse README shows.')
        ->assertSuccessful();

    expect(File::get(base_path('routes/web.php')))->not->toContain('chat/new')
        ->and(substr_count(File::get(base_path('routes/web.php')), 'Converse::chat('))->toBe(1);
});

it('publishes pages that start a new conversation by posting to the new conversation route', function (string $adapter, string $page, string $options): void {
    packageJson([$adapter => '^2.0']);

    install(node: false);

    expect(Str::squish(File::get(resource_path("js/pages/{$page}"))))
        ->toContain('<Form')
        ->toContain('action="/chat/new"')
        ->toContain('method="post"')
        ->toContain($options)
        ->not->toContain('<Link')
        ->not->toContain('?new=1')
        ->not->toContain('replaceState');
})->with([
    'vue' => ['@inertiajs/vue3', 'Chat.vue', ':options="{ only: [\'chat\'], reset: [\'chat.messages\'] }"'],
    'react' => ['@inertiajs/react', 'chat.tsx', "options={{ only: ['chat'], reset: ['chat.messages'], }}"],
]);

it('publishes pages that nest only the messages in the infinite scroll', function (string $adapter, string $page): void {
    packageJson([$adapter => '^2.0']);

    install(node: false);

    $contents = File::get(resource_path("js/pages/{$page}"));
    $opens = strpos($contents, '<InfiniteScroll');
    $closes = strpos($contents, '</InfiniteScroll>');

    expect(substr($contents, $opens, $closes - $opens))
        ->toContain('Loading older messages')
        ->toContain('<ChatMessage')
        ->not->toContain('How can I help?')
        ->not->toContain('composer.spacerStyle')
        ->and(strpos($contents, 'How can I help?'))->toBeLessThan($opens)
        ->and(strpos($contents, 'composer.spacerStyle'))->toBeGreaterThan($closes);
})->with([
    'vue' => ['@inertiajs/vue3', 'Chat.vue'],
    'react' => ['@inertiajs/react', 'chat.tsx'],
]);

it('publishes the components the page imports next to it', function (string $adapter, string $page, array $components): void {
    packageJson([$adapter => '^2.0']);

    $this->artisan('converse:install', ['--without-node' => true, '--without-migration-prompt' => true])
        ->expectsConfirmation('Do you plan to use Converse to build a web chat with Vue or React?', 'yes')
        ->expectsOutputToContain('Published the chat page to')
        ->expectsOutputToContain('Published the chat components to')
        ->assertSuccessful();

    expect(File::files(resource_path('js/components/converse')))->toHaveSameSize($components);

    foreach ($components as $component) {
        expect(File::exists(resource_path("js/components/converse/{$component}")))->toBeTrue()
            ->and(File::get(resource_path("js/components/converse/{$component}")))->toContain("from '@laravel/converse-");
    }

    expect(File::get(resource_path("js/pages/{$page}")))->toContain("from '../components/converse/");
})->with([
    'vue' => ['@inertiajs/vue3', 'Chat.vue', ['ApprovalCard.vue', 'ChatComposer.vue', 'ChatMessage.vue', 'MessagePart.vue']],
    'react' => ['@inertiajs/react', 'chat.tsx', ['approval-card.tsx', 'chat-composer.tsx', 'chat-message.tsx', 'message-part.tsx']],
]);

it('leaves an existing component alone and publishes the missing ones when run again', function (): void {
    packageJson(['vue' => '^3.5', '@inertiajs/vue3' => '^2.0']);

    install(node: false);

    File::put(resource_path('js/components/converse/ChatComposer.vue'), 'customised');
    File::delete(resource_path('js/components/converse/ApprovalCard.vue'));

    $this->artisan('converse:install', ['--without-node' => true, '--without-migration-prompt' => true])
        ->expectsConfirmation('Do you plan to use Converse to build a web chat with Vue or React?', 'yes')
        ->expectsOutputToContain('A chat component already exists')
        ->expectsOutputToContain('Published the chat components to')
        ->assertSuccessful();

    expect(File::get(resource_path('js/components/converse/ChatComposer.vue')))->toBe('customised')
        ->and(File::get(resource_path('js/components/converse/ApprovalCard.vue')))->toContain('needs approval');
});

it('says how to render the page when the application has no web routes file', function (): void {
    packageJson(['vue' => '^3.5', '@inertiajs/vue3' => '^2.0']);
    File::delete(base_path('routes/web.php'));

    $this->artisan('converse:install', ['--without-node' => true, '--without-migration-prompt' => true])
        ->expectsConfirmation('Do you plan to use Converse to build a web chat with Vue or React?', 'yes')
        ->expectsOutputToContain("No [routes/web.php] was found, so no chat route was added. Render the page with Converse::chat('assistant') as its [chat] prop.")
        ->assertSuccessful();

    expect(File::exists(base_path('routes/web.php')))->toBeFalse();
});

it('overwrites an existing page and its components when forced', function (): void {
    packageJson(['vue' => '^3.5', '@inertiajs/vue3' => '^2.0']);
    File::ensureDirectoryExists(resource_path('js/pages'));
    File::ensureDirectoryExists(resource_path('js/components/converse'));
    File::put(resource_path('js/pages/Chat.vue'), 'customised');
    File::put(resource_path('js/components/converse/ChatComposer.vue'), 'customised');

    $this->artisan('converse:install', ['--force' => true, '--without-node' => true])
        ->expectsConfirmation('Do you plan to use Converse to build a web chat with Vue or React?', 'yes')
        ->expectsConfirmation('Would you like to run the database migrations now?', 'no')
        ->assertSuccessful();

    expect(File::get(resource_path('js/pages/Chat.vue')))->toContain("<Chat\n        :chat")
        ->and(File::get(resource_path('js/components/converse/ChatComposer.vue')))->toContain('<textarea');
});

it('tells the developer what to run when the Node installation fails', function (): void {
    Process::fake(['*' => Process::result(exitCode: 1)]);
    packageJson(['react' => '^19.0', '@inertiajs/react' => '^2.0']);

    $this->artisan('converse:install')
        ->expectsConfirmation('Do you plan to use Converse to build a web chat with Vue or React?', 'yes')
        ->expectsConfirmation('Would you like to install and build the Node dependencies?', 'yes')
        ->expectsOutputToContain('npm install @laravel/converse-react --ignore-scripts && npm run build')
        ->expectsConfirmation('Would you like to run the database migrations now?', 'no')
        ->assertSuccessful();
});

it('refreshes the Boost skills once the Node dependencies are installed', function (): void {
    $runs = 0;
    Artisan::command('boost:update', function () use (&$runs): void {
        $runs++;
    });
    packageJson(['vue' => '^3.5', '@inertiajs/vue3' => '^2.0']);

    install();

    expect($runs)->toBe(1);
});

it('leaves the Boost skills alone when the Node dependencies are not installed', function (bool $fails): void {
    $runs = 0;
    Artisan::command('boost:update', function () use (&$runs): void {
        $runs++;
    });
    Process::fake(['*' => Process::result(exitCode: $fails ? 1 : 0)]);
    packageJson(['vue' => '^3.5', '@inertiajs/vue3' => '^2.0']);

    install(node: $fails);

    expect($runs)->toBe(0);
})->with([
    'declined' => [false],
    'failed' => [true],
]);

it('registers the assistant agent without scaffolding the web chat when told to', function (): void {
    packageJson(['vue' => '^3.5', '@inertiajs/vue3' => '^2.0']);

    $this->artisan('converse:install', ['--without-web' => true, '--without-migration-prompt' => true])
        ->doesntExpectOutputToContain('web connection')
        ->assertSuccessful();

    expect(File::exists(config_path('converse.php')))->toBeTrue()
        ->and(File::glob(database_path('migrations/*_create_converse_tables.php')))->not->toBeEmpty()
        ->and(File::glob(database_path('migrations/*_create_converse_web_tables.php')))->toBeEmpty()
        ->and(File::glob(database_path('migrations/*_create_agent_conversations_table.php')))->not->toBeEmpty()
        ->and(File::exists(app_path('Ai/Agents/Assistant.php')))->toBeTrue()
        ->and(File::get(base_path('routes/bot.php')))->toEndWith("\nConverse::agent('assistant', Assistant::class)\n    ->connections([\n        // 'slack',\n        // 'telegram',\n        // 'teams',\n        // 'whatsapp',\n    ]);\n")
        ->and(File::exists(resource_path('js/pages/Chat.vue')))->toBeFalse()
        ->and(File::get(base_path('routes/web.php')))->not->toContain('Converse::chat');

    Process::assertNothingRan();
});

it('registers the assistant agent without scaffolding the web chat when declined', function (): void {
    packageJson(['vue' => '^3.5', '@inertiajs/vue3' => '^2.0']);

    $this->artisan('converse:install')
        ->expectsConfirmation('Do you plan to use Converse to build a web chat with Vue or React?', 'no')
        ->expectsConfirmation('Would you like to run the database migrations now?', 'no')
        ->assertSuccessful();

    expect(File::exists(config_path('converse.php')))->toBeTrue()
        ->and(File::glob(database_path('migrations/*_create_converse_web_tables.php')))->toBeEmpty()
        ->and(File::get(base_path('routes/bot.php')))->toContain("Converse::agent('assistant', Assistant::class)")
        ->and(File::get(base_path('routes/bot.php')))->not->toContain("'web'")
        ->and(File::exists(resource_path('js/pages/Chat.vue')))->toBeFalse()
        ->and(File::get(base_path('routes/web.php')))->not->toContain('Converse::chat');

    Process::assertNothingRan();
});

it('skips the migration prompt when told to', function (): void {
    $this->artisan('converse:install', ['--without-web' => true, '--without-migration-prompt' => true])->assertSuccessful();
});

it('runs the migrations when asked', function (): void {
    $migrated = false;

    Artisan::command('migrate', function () use (&$migrated): void {
        $migrated = true;
    });

    $this->artisan('converse:install', ['--without-web' => true])
        ->expectsConfirmation('Would you like to run the database migrations now?', 'yes')
        ->assertSuccessful();

    expect($migrated)->toBeTrue();
});

it('publishes both migrations and says where on a fresh install', function (): void {
    $this->artisan('converse:install', ['--without-web' => true, '--without-migration-prompt' => true])
        ->expectsOutputToContain('Publishing [converse-migrations] assets.')
        ->expectsOutputToContain('Published the Laravel AI conversation migration to [')
        ->doesntExpectOutputToContain('already')
        ->assertSuccessful();

    expect(File::glob(database_path('migrations/*_create_converse_tables.php')))->toHaveCount(1)
        ->and(File::glob(database_path('migrations/*_create_agent_conversations_table.php')))->toHaveCount(1);
});

it('says the Converse migration is already published instead of publishing it again', function (): void {
    File::put(database_path('migrations/2026_01_01_000000_create_converse_tables.php'), 'existing');

    $this->artisan('converse:install', ['--without-web' => true, '--without-migration-prompt' => true])
        ->expectsOutputToContain('The Converse migration is already published.')
        ->doesntExpectOutputToContain('Publishing [converse-migrations] assets.')
        ->expectsOutputToContain('Published the Laravel AI conversation migration to [')
        ->assertSuccessful();

    expect(File::glob(database_path('migrations/*_create_converse_tables.php')))->toBe([database_path('migrations/2026_01_01_000000_create_converse_tables.php')]);
});

it('says the web chat migration is already published instead of publishing it again', function (): void {
    File::put(database_path('migrations/2026_01_01_000001_create_converse_web_tables.php'), 'existing');

    $this->artisan('converse:install', ['--without-migration-prompt' => true])
        ->expectsConfirmation('Do you plan to use Converse to build a web chat with Vue or React?', 'yes')
        ->expectsOutputToContain('The Converse web chat migration is already published.')
        ->doesntExpectOutputToContain('Publishing [converse-web-migrations] assets.')
        ->assertSuccessful();

    expect(File::glob(database_path('migrations/*_create_converse_web_tables.php')))->toBe([database_path('migrations/2026_01_01_000001_create_converse_web_tables.php')]);
});

it('says the Laravel AI conversation migration is already published instead of copying it again', function (): void {
    File::put(database_path('migrations/2026_01_11_000001_create_agent_conversations_table.php'), 'existing');

    $this->artisan('converse:install', ['--without-web' => true, '--without-migration-prompt' => true])
        ->expectsOutputToContain('The Laravel AI conversation migration is already published.')
        ->doesntExpectOutputToContain('Published the Laravel AI conversation migration')
        ->assertSuccessful();

    expect(File::glob(database_path('migrations/*_create_agent_conversations_table.php')))->toBe([database_path('migrations/2026_01_11_000001_create_agent_conversations_table.php')]);
});

it('skips the Laravel AI conversation migration when its table already exists', function (): void {
    Schema::create('agent_conversations', fn ($table) => $table->string('id'));

    $this->artisan('converse:install', ['--without-web' => true, '--without-migration-prompt' => true])
        ->expectsOutputToContain('The [agent_conversations] table already exists, so the Laravel AI conversation migration was not published.')
        ->doesntExpectOutputToContain('Published the Laravel AI conversation migration')
        ->assertSuccessful();

    expect(File::glob(database_path('migrations/*_create_agent_conversations_table.php')))->toBeEmpty();
});

it('checks the conversations table Laravel AI is configured to use', function (): void {
    config()->set('ai.conversations.tables.conversations', 'bot_conversations');
    Schema::create('bot_conversations', fn ($table) => $table->string('id'));

    $this->artisan('converse:install', ['--without-web' => true, '--without-migration-prompt' => true])
        ->expectsOutputToContain('The [bot_conversations] table already exists, so the Laravel AI conversation migration was not published.')
        ->assertSuccessful();

    expect(File::glob(database_path('migrations/*_create_agent_conversations_table.php')))->toBeEmpty();
});

it('publishes the Laravel AI conversation migration when the database cannot be reached', function (): void {
    config()->set('database.connections.unreachable', ['driver' => 'sqlite', 'database' => base_path('missing/database.sqlite')]);
    config()->set('ai.conversations.connection', 'unreachable');

    $this->artisan('converse:install', ['--without-web' => true, '--without-migration-prompt' => true])
        ->expectsOutputToContain('Published the Laravel AI conversation migration to [')
        ->doesntExpectOutputToContain('already')
        ->assertSuccessful();

    expect(File::glob(database_path('migrations/*_create_agent_conversations_table.php')))->toHaveCount(1);
});

it('says both migrations are already published when run again', function (): void {
    $this->artisan('converse:install', ['--without-web' => true, '--without-migration-prompt' => true])->assertSuccessful();

    $this->travel(5)->seconds();

    $this->artisan('converse:install', ['--without-web' => true, '--without-migration-prompt' => true])
        ->expectsOutputToContain('The Converse migration is already published.')
        ->expectsOutputToContain('The Laravel AI conversation migration is already published.')
        ->doesntExpectOutputToContain('Publishing [converse-migrations] assets.')
        ->doesntExpectOutputToContain('Published the Laravel AI conversation migration')
        ->assertSuccessful();

    expect(File::glob(database_path('migrations/*_create_converse_tables.php')))->toHaveCount(1)
        ->and(File::glob(database_path('migrations/*_create_agent_conversations_table.php')))->toHaveCount(1);
});
