<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Teams\Concerns;

use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Setup;
use Laravel\Prompts\Elements\Element;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

trait ConfiguresTeamsBot
{
    protected const string GUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /**
     * @return array<int, string>
     */
    public function setupRequirements(): array
    {
        return [
            'A Microsoft 365 account that may upload custom Teams apps',
        ];
    }

    public function setup(Setup $setup): void
    {
        $url = $setup->webhookUrl();
        $current = $this->hasWorkingCredentials() ? $this->token('client_id') : null;

        if ($current !== null) {
            info("<comment>{$current}</comment> <info>is already configured.</info>");
        }

        $teams = $current !== null && confirm("Continue setup with the bot [{$current}]?", hint: 'Choose no to connect a different bot.')
            ? $this
            : $this->askForCredentials($url);

        $setup->writeEnvironment([
            'client_id' => $teams->token('client_id'),
            'client_secret' => $teams->token('client_secret'),
            'tenant_id' => $teams->token('tenant_id'),
        ]);

        $setup->finish('Your Teams bot is ready', [
            "Make sure the bot's HTTPS endpoint in the ".Element::link('https://dev.teams.microsoft.com/bots', 'Teams Developer Portal')." is [{$url}].",
            'Add the bot to an app under Apps, then App features, then Bot, and choose Preview in Teams to message it.',
        ]);
    }

    protected function askForCredentials(string $url): static
    {
        callout('Create your Teams bot', [
            Element::numberedList([
                'Open '.Element::link('https://dev.teams.microsoft.com/bots', 'Bot management').' in the Teams Developer Portal and create a new bot',
                "Under Configure, choose HTTPS endpoint and enter [{$url}]",
                'Under Client secrets, add a secret and copy its value',
            ]),
        ]);

        while (true) {
            $teams = $this->withConfig([
                'client_id' => text(
                    label: 'What is your bot ID?',
                    placeholder: '00000000-0000-0000-0000-000000000000',
                    required: true,
                    validate: fn (string $id): ?string => $this->guidError($id, 'A bot ID'),
                    transform: fn (string $id): string => trim($id),
                ),
                'client_secret' => password(
                    label: 'What is the client secret?',
                    required: true,
                    hint: 'Paste the secret value, not its ID.',
                    transform: fn (string $secret): string => trim($secret),
                ),
                'tenant_id' => text(
                    label: 'What is your Microsoft Entra tenant ID?',
                    placeholder: '00000000-0000-0000-0000-000000000000',
                    validate: fn (string $id): ?string => $id === '' ? null : $this->guidError($id, 'A tenant ID'),
                    hint: 'Leave empty for a bot that any organization may install.',
                    transform: fn (string $id): string => trim($id),
                ),
            ]);

            if ($teams->hasWorkingCredentials()) {
                return $teams;
            }

            error('Microsoft Entra rejected these credentials.');
        }
    }

    protected function hasWorkingCredentials(): bool
    {
        if ($this->token('client_id') === '' || $this->token('client_secret') === '') {
            return false;
        }

        try {
            $this->accessToken();
        } catch (DriverException) {
            return false;
        }

        return true;
    }

    protected function guidError(string $value, string $label): ?string
    {
        return preg_match(static::GUID, trim($value)) === 1 ? null : "{$label} looks like [00000000-0000-0000-0000-000000000000].";
    }
}
