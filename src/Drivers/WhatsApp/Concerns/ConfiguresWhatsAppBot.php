<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\WhatsApp\Concerns;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Setup;
use Laravel\Prompts\Elements\Element;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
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

        $businessAccountId = $this->askForBusinessAccountId();
        $verifyToken = $this->askForVerifyToken();

        $setup->writeEnvironment([
            'access_token' => $whatsapp->token('access_token'),
            'phone_number_id' => $whatsapp->token('phone_number_id'),
            'business_account_id' => $businessAccountId,
            'app_secret' => $whatsapp->token('app_secret'),
            'verify_token' => $verifyToken,
        ]);

        if ($whatsapp->subscribeApp($businessAccountId)) {
            info("Subscribed this app to WhatsApp Business Account <comment>[{$businessAccountId}]</comment>.");
        } else {
            note("Could not subscribe this app to WhatsApp Business Account [{$businessAccountId}]. Inbound messages will not arrive until the app is subscribed.");
        }

        $setup->finish('Your WhatsApp bot is ready', [
            'In the '.Element::link('https://developers.facebook.com/apps', 'Meta App Dashboard').", open WhatsApp → Configuration and set the Callback URL to [{$url}].",
            "Paste Verify Token [{$verifyToken}] into the Meta webhook settings and subscribe to the [messages] field.",
            'Add your personal WhatsApp number as a test recipient under API Setup, then message the business number to test.',
        ]);
    }

    protected function askForBusinessAccountId(): string
    {
        return text(
            label: 'What is your WhatsApp Business Account ID?',
            default: $this->token('business_account_id'),
            required: true,
            hint: 'Meta labels this Message account ID under WhatsApp → API Setup.',
            transform: fn (string $id): string => trim($id),
        );
    }

    protected function askForVerifyToken(): string
    {
        $token = text(
            label: 'What Verify Token should Meta send?',
            default: $this->token('verify_token'),
            hint: 'Leave blank to generate a random token. Paste the same value into Meta.',
            transform: fn (string $token): string => trim($token),
        );

        return $token !== '' ? $token : Str::random(40);
    }

    protected function askForCredentials(string $url): static
    {
        callout('Connect WhatsApp Cloud API', [
            Element::numberedList([
                'Open '.Element::link('https://developers.facebook.com/apps', 'Meta for Developers').' and create or select a WhatsApp app',
                'Under WhatsApp → API Setup, copy the Phone number ID, Message account ID, and a permanent access token',
                'Create an App Secret under App settings → Basic',
                "Under WhatsApp → Configuration, set the Callback URL to [{$url}] and the Verify Token printed when this command finishes",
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
            ]);

            if ($whatsapp->hasWorkingCredentials()) {
                return $whatsapp;
            }

            error('WhatsApp rejected these credentials. Check the Phone number ID and access token.');
        }
    }

    protected function subscribeApp(string $businessAccountId): bool
    {
        if ($businessAccountId === '' || $this->token('access_token') === '') {
            return false;
        }

        try {
            Http::withToken($this->token('access_token'))
                ->timeout(static::API_TIMEOUT)
                ->asJson()
                ->post(static::API.'/'.rawurlencode($businessAccountId).'/subscribed_apps')
                ->throw();
        } catch (RequestException) {
            return false;
        }

        return true;
    }

    protected function hasCredentials(): bool
    {
        return $this->token('access_token') !== ''
            && $this->token('phone_number_id') !== ''
            && $this->token('app_secret') !== '';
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
