<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\WhatsApp\Concerns;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Setup;
use Laravel\Prompts\Elements\Element;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

trait ConfiguresWhatsAppBot
{
    /**
     * @return array<int, string>
     */
    public function setupRequirements(): array
    {
        return [
            'A Meta developer account with a WhatsApp Business app',
            'A WhatsApp business phone number and permanent access token',
        ];
    }

    public function setup(Setup $setup): void
    {
        $url = $setup->webhookUrl();
        $current = $this->hasCredentials() ? $this->token('phone_number_id') : null;

        if ($current !== null) {
            info("<comment>{$current}</comment> <info>is already configured.</info>");
        }

        $whatsapp = $current !== null && confirm("Continue setup with phone number ID [{$current}]?", hint: 'Choose no to connect a different number.')
            ? $this
            : $this->askForCredentials($url);

        $setup->writeEnvironment([
            'access_token' => $whatsapp->token('access_token'),
            'phone_number_id' => $whatsapp->token('phone_number_id'),
            'app_secret' => $whatsapp->token('app_secret'),
            'verify_token' => $whatsapp->token('verify_token'),
        ]);

        $setup->finish('Your WhatsApp bot is ready', [
            'In the '.Element::link('https://developers.facebook.com/apps', 'Meta App Dashboard').", open WhatsApp → Configuration and set the Callback URL to [{$url}].",
            'Use the same Verify Token you entered here, subscribe to the [messages] field, and message the business number to test.',
        ]);
    }

    protected function askForCredentials(string $url): static
    {
        callout('Connect WhatsApp Cloud API', [
            Element::numberedList([
                'Open '.Element::link('https://developers.facebook.com/apps', 'Meta for Developers').' and create or select a WhatsApp app',
                'Under WhatsApp → API Setup, copy the Phone number ID and a permanent access token',
                "Under WhatsApp → Configuration, set the Callback URL to [{$url}] after this command finishes",
                'Create an App Secret under App settings → Basic, and choose any Verify Token string',
            ]),
        ]);

        while (true) {
            $whatsapp = $this->withConfig([
                'phone_number_id' => text(
                    label: 'What is your Phone number ID?',
                    required: true,
                    transform: fn (string $id): string => trim($id),
                ),
                'access_token' => password(
                    label: 'What is your access token?',
                    required: true,
                    hint: 'Prefer a permanent System User token.',
                    transform: fn (string $token): string => trim($token),
                ),
                'app_secret' => password(
                    label: 'What is your App Secret?',
                    required: true,
                    transform: fn (string $secret): string => trim($secret),
                ),
                'verify_token' => text(
                    label: 'What Verify Token should Meta send?',
                    required: true,
                    hint: 'Any secret string. You will paste the same value into the Meta webhook settings.',
                    transform: fn (string $token): string => trim($token),
                ),
            ]);

            if ($whatsapp->hasWorkingCredentials()) {
                return $whatsapp;
            }

            error('WhatsApp rejected these credentials. Check the Phone number ID and access token.');
        }
    }

    protected function hasCredentials(): bool
    {
        return $this->token('access_token') !== ''
            && $this->token('phone_number_id') !== ''
            && $this->token('app_secret') !== ''
            && $this->token('verify_token') !== '';
    }

    protected function hasWorkingCredentials(): bool
    {
        if (! $this->hasCredentials()) {
            return false;
        }

        try {
            Http::withToken($this->token('access_token'))
                ->timeout(static::API_TIMEOUT)
                ->get(static::API.'/'.rawurlencode($this->token('phone_number_id')))
                ->throw();
        } catch (RequestException) {
            return false;
        }

        return true;
    }
}
