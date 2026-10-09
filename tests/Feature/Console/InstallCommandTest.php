<?php

declare(strict_types=1);

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Laravel\Converse\Tests\Fixtures\UsesOwnApplicationSkeleton;

pest()->use(UsesOwnApplicationSkeleton::class);

beforeAll(fn () => static::copyApplicationSkeleton());

afterAll(fn () => static::removeApplicationSkeleton());

beforeEach(function (): void {
    expect(base_path())->toBe(static::applicationBasePath());

    File::put(base_path('routes/web.php'), "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n");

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
        ...File::glob(database_path('migrations/*_create_agent_conversations_table.php')),
    ]);

    File::deleteDirectory(app_path('Bots'));
    File::deleteDirectory(resource_path('js'));
});

function packageJson(array $dependencies, array $devDependencies = []): void
{
    File::put(base_path('package.json'), json_encode(['dependencies' => $dependencies, 'devDependencies' => $devDependencies]));
}

function install(bool $node = true): void
{
    test()->artisan('converse:install')
        ->expectsConfirmation('Would you like to install and build the Node dependencies?', $node ? 'yes' : 'no')
        ->expectsConfirmation('Would you like to run the database migrations now?', 'no')
        ->assertSuccessful();
}

it('publishes Converse, registers an assistant bot on the web connection and scaffolds an Inertia Vue page', function (): void {
    packageJson(['vue' => '^3.5', '@inertiajs/vue3' => '^2.0']);
    File::put(base_path('pnpm-lock.yaml'), '');

    install();

    expect(File::exists(config_path('converse.php')))->toBeTrue()
        ->and(File::glob(database_path('migrations/*_create_converse_tables.php')))->not->toBeEmpty()
        ->and(File::get(File::glob(database_path('migrations/*_create_agent_conversations_table.php'))[0]))
        ->toBe(File::get(File::glob(__DIR__.'/../../../vendor/laravel/ai/database/migrations/*_create_agent_conversations_table.php')[0]))
        ->and(File::exists(config_path('ai.php')))->toBeFalse()
        ->and(File::isDirectory(base_path('stubs')))->toBeFalse()
        ->and(File::get(app_path('Bots/Assistant.php')))->toContain('class Assistant implements HandlesMentions')
        ->and(File::get(base_path('routes/bot.php')))
        ->toStartWith("<?php\n\nuse App\\Bots\\Assistant;\nuse Laravel\\Converse\\Facades\\Converse;\n\n// use App\\Ai\\Agents\\SupportAgent;")
        ->toEndWith("\nConverse::bot('assistant', Assistant::class)->connection('web');\n")
        ->and(File::get(resource_path('js/pages/Chat.vue')))->toContain("from '@laravel/converse-vue'")
        ->and(File::get(resource_path('js/pages/Chat.vue')))->toContain("<Chat\n        :chat")
        ->and(File::get(base_path('routes/web.php')))
        ->toStartWith("<?php\n\nuse Illuminate\\Http\\Request;\nuse Illuminate\\Support\\Facades\\Route;\nuse Inertia\\Inertia;\nuse Laravel\\Converse\\Facades\\Converse;\n\nRoute::get('chat', function (Request \$request) {")
        ->toContain("Inertia::render('Chat'")
        ->toContain("Converse::chat('assistant', new: \$request->boolean('new'))");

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

    $this->artisan('converse:install', ['--without-migration-prompt' => true])->assertSuccessful();

    expect(File::get(base_path('routes/bot.php')))->toBe(<<<'PHP'
        <?php

        use App\Bots\Assistant;
        use Laravel\Converse\Facades\Converse;

        Converse::bot('assistant', Assistant::class)->connection('web');

        PHP);
});

it('tells the developer how to reach the chat page', function (): void {
    packageJson(['react' => '^19.0', '@inertiajs/react' => '^2.0']);

    $this->artisan('converse:install', ['--without-node' => true, '--without-migration-prompt' => true])
        ->expectsOutputToContain('Visit [/chat], or link it from your navigation.')
        ->assertSuccessful();
});

it('leaves an assistant bot registered elsewhere alone and says how to bind it to the web', function (): void {
    File::put(base_path('routes/bot.php'), "<?php\n\nConverse::bot('assistant', SupportBot::class)->connection('slack');\n");

    $this->artisan('converse:install', ['--without-migration-prompt' => true])
        ->expectsOutputToContain("Bind it to the web connection with ->connection('web')")
        ->assertSuccessful();

    expect(File::get(base_path('routes/bot.php')))->not->toContain("connection('web')");
});

it('adds its route next to another chat route', function (): void {
    packageJson(['vue' => '^3.5', '@inertiajs/vue3' => '^2.0']);
    File::append(base_path('routes/web.php'), "\nRoute::get('support', fn () => Converse::chat('support'));\n");

    install(node: false);

    expect(File::get(base_path('routes/web.php')))->toContain("Converse::chat('assistant'");
});

it('publishes a component without a route when the application does not use Inertia', function (): void {
    packageJson([], ['vue' => '^3.5']);

    install(node: false);

    expect(File::exists(resource_path('js/components/Chat.vue')))->toBeTrue()
        ->and(File::get(base_path('routes/web.php')))->not->toContain('Converse::chat(');

    Process::assertNothingRan();
});

it('publishes no page when the application uses neither Vue nor React', function (): void {
    $this->artisan('converse:install')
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
        ->expectsOutputToContain('A chat page already exists')
        ->expectsConfirmation('Would you like to install and build the Node dependencies?', 'no')
        ->expectsConfirmation('Would you like to run the database migrations now?', 'no')
        ->assertSuccessful();

    expect(File::get(resource_path('js/pages/Chat.vue')))->toBe('customised')
        ->and(File::glob(database_path('migrations/*_create_converse_tables.php')))->toHaveCount(1)
        ->and(File::glob(database_path('migrations/*_create_agent_conversations_table.php')))->toHaveCount(1)
        ->and(substr_count(File::get(base_path('routes/bot.php')), "'assistant'"))->toBe(1)
        ->and(substr_count(File::get(base_path('routes/web.php')), 'Converse::chat('))->toBe(1);
});

it('overwrites an existing page when forced', function (): void {
    packageJson(['vue' => '^3.5', '@inertiajs/vue3' => '^2.0']);
    File::ensureDirectoryExists(resource_path('js/pages'));
    File::put(resource_path('js/pages/Chat.vue'), 'customised');

    $this->artisan('converse:install', ['--force' => true, '--without-node' => true])
        ->expectsConfirmation('Would you like to run the database migrations now?', 'no')
        ->assertSuccessful();

    expect(File::get(resource_path('js/pages/Chat.vue')))->toContain("<Chat\n        :chat");
});

it('tells the developer what to run when the Node installation fails', function (): void {
    Process::fake(['*' => Process::result(exitCode: 1)]);
    packageJson(['react' => '^19.0']);

    $this->artisan('converse:install')
        ->expectsConfirmation('Would you like to install and build the Node dependencies?', 'yes')
        ->expectsOutputToContain('npm install @laravel/converse-react --ignore-scripts && npm run build')
        ->expectsConfirmation('Would you like to run the database migrations now?', 'no')
        ->assertSuccessful();
});

it('skips the migration prompt when told to', function (): void {
    $this->artisan('converse:install', ['--without-migration-prompt' => true])->assertSuccessful();
});

it('runs the migrations when asked', function (): void {
    $migrated = false;

    Artisan::command('migrate', function () use (&$migrated): void {
        $migrated = true;
    });

    $this->artisan('converse:install')
        ->expectsConfirmation('Would you like to run the database migrations now?', 'yes')
        ->assertSuccessful();

    expect($migrated)->toBeTrue();
});
