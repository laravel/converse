<?php

declare(strict_types=1);

namespace Laravel\Converse\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Process;
use Laravel\Ai\AiServiceProvider;
use Laravel\Converse\Facades\Converse;
use ReflectionClass;
use Symfony\Component\Process\Process as SymfonyProcess;

use function Laravel\Prompts\confirm;

#[Signature('converse:install
                {--force : Overwrite a chat page that already exists}
                {--without-node : Do not install the Node dependencies}
                {--without-migration-prompt : Do not prompt to run pending migrations}')]
#[Description('Install Converse and scaffold a web chat')]
class InstallCommand extends Command
{
    protected const string BOT = 'assistant';

    protected const string BOT_CLASS = 'Assistant';

    /**
     * @var array<string, array{page: string, extension: string, inertia: string}>
     */
    protected const array FRAMEWORKS = [
        'vue' => ['page' => 'Chat', 'extension' => 'vue', 'inertia' => '@inertiajs/vue3'],
        'react' => ['page' => 'chat', 'extension' => 'tsx', 'inertia' => '@inertiajs/react'],
    ];

    public function handle(Filesystem $files): int
    {
        $this->call('vendor:publish', ['--tag' => ['converse-config', 'converse-bots']]);

        $this->publishMigrations($files);

        $this->installBot($files);

        $framework = $this->framework();

        if ($framework === null) {
            $this->components->warn('No Vue or React dependency was found in [package.json], so no chat page was published.');
        } else {
            $this->publishPage($files, $framework);
            $this->installNodeDependencies($framework);
        }

        if (! $this->option('without-migration-prompt') && confirm('Would you like to run the database migrations now?', default: true)) {
            $this->call('migrate');
        }

        return static::SUCCESS;
    }

    protected function publishMigrations(Filesystem $files): void
    {
        if ($files->glob(database_path('migrations/*_create_converse_tables.php')) === []) {
            $this->call('vendor:publish', ['--tag' => 'converse-migrations']);
        }

        if ($files->glob(database_path('migrations/*_create_agent_conversations_table.php')) === []) {
            $this->publishAgentConversationsMigration($files);
        }
    }

    protected function publishAgentConversationsMigration(Filesystem $files): void
    {
        $migrations = dirname((string) new ReflectionClass(AiServiceProvider::class)->getFileName(), 2).'/database/migrations';

        foreach ($files->glob($migrations.'/*_create_agent_conversations_table.php') as $migration) {
            $path = database_path('migrations/'.Date::now()->format('Y_m_d_His').'_create_agent_conversations_table.php');

            $files->copy($migration, $path);

            $this->components->info("Published the Laravel AI conversation migration to [{$path}].");
        }
    }

    protected function installBot(Filesystem $files): void
    {
        if (! $files->exists(app_path('Bots/'.static::BOT_CLASS.'.php'))) {
            $this->call('make:bot', ['name' => static::BOT_CLASS]);
        }

        $routes = base_path('routes/bot.php');
        $contents = $files->get($routes);

        $registration = $this->stub($files, 'bot-registration', [
            'bot' => static::BOT,
            'class' => static::BOT_CLASS,
        ]);

        if (str_contains($contents, trim($registration))) {
            return;
        }

        if (str_contains($contents, "'".static::BOT."'")) {
            $this->components->warn('An ['.static::BOT."] bot is already registered in [routes/bot.php]. Bind it to the web connection with ->connection('web').");

            return;
        }

        $imports = [$this->laravel->getNamespace().'Bots\\'.static::BOT_CLASS, Converse::class];

        $files->put($routes, $this->withImports($contents, $imports).$registration);

        $this->components->info('Registered the ['.static::BOT.'] bot on the web connection in [routes/bot.php].');
    }

    protected function publishPage(Filesystem $files, string $framework): void
    {
        ['page' => $page, 'extension' => $extension, 'inertia' => $adapter] = static::FRAMEWORKS[$framework];

        $inertia = $this->packageJsonHas($adapter);
        $directory = $inertia ? 'pages' : 'components';
        $path = resource_path("js/{$directory}/{$page}.{$extension}");

        if ($files->exists($path) && ! $this->option('force')) {
            $this->components->warn("A chat page already exists at [{$path}].");
        } else {
            $files->ensureDirectoryExists(dirname($path));
            $files->put($path, $this->stub($files, "chat.{$extension}"));

            $this->components->info("Published the chat page to [{$path}].");
        }

        if (! $inertia) {
            $this->components->info("Mount the component with the payload of Converse::chat('".static::BOT."') as its [chat] prop.");

            return;
        }

        $this->registerRoute($files, $page);
    }

    protected function registerRoute(Filesystem $files, string $page): void
    {
        $routes = base_path('routes/web.php');

        if (! $files->exists($routes) || str_contains($files->get($routes), "Converse::chat('".static::BOT."'")) {
            return;
        }

        $contents = $this->withImports($files->get($routes), [Request::class, 'Inertia\\Inertia', Converse::class]);

        $files->put($routes, $contents.$this->stub($files, 'route', ['uri' => 'chat', 'page' => $page, 'bot' => static::BOT]));

        $this->components->info('Added the [/chat] route to [routes/web.php].');
        $this->components->info('Visit [/chat], or link it from your navigation.');
    }

    /**
     * @param  array<int, string>  $classes
     */
    protected function withImports(string $contents, array $classes): string
    {
        preg_match_all('/^use ([\\w\\\\]+);\n/m', $contents, $matches);

        $imports = collect($matches[1])
            ->merge($classes)
            ->unique()
            ->sort(fn (string $first, string $second): int => strcasecmp(str_replace('\\', ' ', $first), str_replace('\\', ' ', $second)))
            ->map(fn (string $class): string => "use {$class};\n")
            ->implode('');

        if ($matches[0] === []) {
            return rtrim((string) preg_replace('/^<\?php\s*/', "<?php\n\n{$imports}\n", $contents, 1))."\n";
        }

        $position = (int) strpos($contents, $matches[0][0]);

        return substr_replace((string) preg_replace('/^use [\\w\\\\]+;\n/m', '', $contents), $imports, $position, 0);
    }

    protected function installNodeDependencies(string $framework): void
    {
        if ($this->option('without-node') || ! confirm('Would you like to install and build the Node dependencies?', default: true)) {
            return;
        }

        $package = "@laravel/converse-{$framework}";

        $commands = match (true) {
            $this->hasLockFile('yarn.lock') => ["yarn add {$package} --ignore-scripts", 'yarn run build'],
            $this->hasLockFile('pnpm-lock.yaml') => ["pnpm add {$package} --ignore-scripts", 'pnpm run build'],
            $this->hasLockFile('bun.lock', 'bun.lockb') => ["bun add {$package} --ignore-scripts", 'bun run build'],
            default => ["npm install {$package} --ignore-scripts", 'npm run build'],
        };

        $command = implode(' && ', $commands);

        if (Process::path(base_path())->tty(SymfonyProcess::isTtySupported())->run($command)->failed()) {
            $this->components->warn("Node dependency installation failed. Please run the following command manually: {$command}");

            return;
        }

        $this->components->info('Node dependencies installed successfully.');
    }

    protected function framework(): ?string
    {
        return match (true) {
            $this->packageJsonHas('@inertiajs/vue3') => 'vue',
            $this->packageJsonHas('@inertiajs/react') => 'react',
            $this->packageJsonHas('vue') => 'vue',
            $this->packageJsonHas('react') => 'react',
            default => null,
        };
    }

    protected function packageJsonHas(string $package): bool
    {
        $path = base_path('package.json');

        if (! file_exists($path)) {
            return false;
        }

        $packageJson = (array) json_decode((string) file_get_contents($path), true);

        return isset($packageJson['dependencies'][$package]) || isset($packageJson['devDependencies'][$package]);
    }

    protected function hasLockFile(string ...$names): bool
    {
        return array_any($names, fn (string $name): bool => file_exists(base_path($name)));
    }

    /**
     * @param  array<string, string>  $replacements
     */
    protected function stub(Filesystem $files, string $name, array $replacements = []): string
    {
        $contents = $files->get(__DIR__.'/../../stubs/converse/'.$name.'.stub');

        foreach ($replacements as $key => $value) {
            $contents = str_replace('{{ '.$key.' }}', $value, $contents);
        }

        return $contents;
    }
}
