<?php

declare(strict_types=1);

namespace Laravel\Converse\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Collection;
use Laravel\Converse\Bot;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\Drivers\ProvidesSetup;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Exceptions\ConverseException;
use Laravel\Converse\Setup;
use Laravel\Prompts\Elements\Element;
use RuntimeException;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\info;
use function Laravel\Prompts\select;

#[Signature('converse:setup {connection? : The chat platform connection to set up}
                            {--bot= : The bot that answers on the connection}
                            {--force : Force the operation to run when in production}')]
#[Description('Connect a chat platform to one of your bots')]
class SetupCommand extends Command
{
    use ConfirmableTrait;

    public function handle(BotRegistrar $registrar, ConverseManager $manager): int
    {
        try {
            return $this->connect($registrar, $manager);
        } catch (ConverseException|HttpClientException|RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return static::FAILURE;
        }
    }

    protected function connect(BotRegistrar $registrar, ConverseManager $manager): int
    {
        $drivers = $this->drivers($manager);

        if ($drivers->isEmpty()) {
            $this->components->error('None of your connections support terminal setup.');

            return static::FAILURE;
        }

        $connection = (string) ($this->argument('connection') ?? select(
            'Which connection would you like to set up?',
            $drivers->map(fn (ProvidesSetup $driver): string => $this->connectionLabel($driver))->all(),
        ));
        $driver = $drivers->get($connection);

        if (! $driver instanceof ProvidesSetup) {
            $this->components->error("The [{$connection}] connection does not support terminal setup. Choose one of [{$drivers->keys()->implode(', ')}].");

            return static::FAILURE;
        }

        $bot = $this->bot($registrar, $connection);

        if (! $bot instanceof Bot) {
            return static::FAILURE;
        }

        if (! $this->confirmToProceed()) {
            return static::FAILURE;
        }

        info("Connecting <comment>{$bot->name()}</comment> <info>bot to</info> <comment>{$this->connectionLabel($driver)}</comment>");

        if ($this->laravel->configurationIsCached()) {
            $this->components->warn('Your configuration is cached. Run [php artisan config:clear] when setup finishes.');
        }

        callout('Requirements', [
            Element::bulletedList(
                array_merge([
                    'A public HTTPS URL',
                ], $driver->setupRequirements()),
            ),
        ]);

        $driver->setup(new Setup($bot, $connection, $this->laravel->environmentFilePath(), $this->driverLabel($driver->platform())));

        return static::SUCCESS;
    }

    /**
     * @return Collection<string, ProvidesSetup>
     */
    protected function drivers(ConverseManager $manager): Collection
    {
        return collect(config()->array('converse.connections', []))
            ->keys()
            ->mapWithKeys(fn (int|string $name): array => [(string) $name => $manager->instance((string) $name)])
            ->whereInstanceOf(ProvidesSetup::class);
    }

    protected function connectionLabel(ProvidesSetup $driver): string
    {
        $label = $this->driverLabel($driver->platform());

        return $driver->connection() === $driver->platform() ? $label : "{$label} ({$driver->connection()})";
    }

    protected function driverLabel(string $platform): string
    {
        return match ($platform) {
            'github' => 'GitHub',
            'teams' => 'Microsoft Teams',
            'whatsapp' => 'WhatsApp',
            default => ucfirst($platform),
        };
    }

    protected function bot(BotRegistrar $registrar, string $connection): ?Bot
    {
        $bots = $registrar->bots()->filter(fn (Bot $bot): bool => $bot->hasConnection($connection));

        if ($bots->isEmpty()) {
            $this->components->error("No bot uses the [{$connection}] connection. Add ->connection('{$connection}') to a bot in [routes/bot.php].");

            return null;
        }

        $name = (string) ($this->option('bot') ?? ($bots->count() === 1
            ? $bots->keys()->first()
            : select('Which bot should answer on this connection?', $bots->keys()->all())));

        if (! $bots->has($name)) {
            $this->components->error("The [{$name}] bot does not use the [{$connection}] connection.");

            return null;
        }

        return $bots->get($name);
    }
}
