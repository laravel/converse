<?php

declare(strict_types=1);

namespace Laravel\Converse\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\HttpClientException;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\Drivers\RegistersWebhooks;
use Laravel\Converse\Exceptions\ConverseException;

#[Signature('converse:webhook-register {bot : The bot receiving the webhooks}
                                      {connection : The chat platform connection name}
                                      {--url= : The URL to register instead of the bot\'s webhook route}')]
#[Description("Register a bot's webhook URL with a chat platform")]
class WebhookRegisterCommand extends Command
{
    public function handle(BotRegistrar $registrar): int
    {
        $bot = (string) $this->argument('bot');
        $connection = (string) $this->argument('connection');
        $url = (string) ($this->option('url') ?: route('converse.webhook', ['bot' => $bot, 'connection' => $connection]));

        try {
            $driver = $registrar->connection($connection, $bot);

            if (! $driver instanceof RegistersWebhooks) {
                $this->components->error("Connection [{$connection}] does not register webhooks. Add [{$url}] to the platform's settings instead.");

                return static::FAILURE;
            }

            $driver->registerWebhook($url);
        } catch (ConverseException|HttpClientException $exception) {
            $this->components->error($exception->getMessage());

            return static::FAILURE;
        }

        $this->components->info("Webhook [{$url}] registered on [{$connection}].");

        return static::SUCCESS;
    }
}
