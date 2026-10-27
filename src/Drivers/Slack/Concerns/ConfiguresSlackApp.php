<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Slack\Concerns;

use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Laravel\Converse\Exceptions\ConverseException;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Setup;
use Laravel\Prompts\Elements\Element;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\password;
use function Laravel\Prompts\spin;

trait ConfiguresSlackApp
{
    /** @var array<int, string> */
    protected const array SCOPES = [
        'app_mentions:read', 'assistant:write', 'channels:history', 'channels:read', 'chat:write', 'chat:write.public',
        'commands', 'files:read', 'files:write', 'groups:history', 'groups:read', 'im:history', 'im:read', 'im:write',
        'mpim:history', 'mpim:read', 'reactions:read', 'reactions:write', 'users:read',
    ];

    /** @var array<int, string> */
    protected const array EVENTS = [
        'app_mention', 'message.channels', 'message.groups', 'message.im', 'message.mpim', 'reaction_added', 'reaction_removed',
    ];

    public function setup(Setup $setup): void
    {
        $identity = $this->identity();
        $keep = $identity !== null && confirm("Keep using @{$identity['user']} in {$identity['team']}?", hint: 'Choose no to create a new app.');
        $configuration = $this->withConfig(['bot_token' => $this->askForConfigurationToken()]);

        if ($keep) {
            $slack = $this;
            $manifest = (array) $configuration->api('apps.manifest.export', ['app_id' => $identity['app_id']], true)['manifest'];
            $secret = $this->token('webhook_secret') ?: $this->askForSigningSecret($identity['app_id']);
        } else {
            $manifest = $this->manifest($setup->bot()->name());
            $created = $configuration->api('apps.manifest.create', ['manifest' => json_encode(Arr::except($manifest, 'settings'))], true);
            $secret = (string) Arr::get($created, 'credentials.signing_secret');
            $slack = $this->withConfig(['bot_token' => $this->askForBotToken((string) $created['app_id'])]);
            $identity = $slack->identity() ?? throw new DriverException('Slack did not accept the bot token.');
        }

        $url = $setup->webhookUrl();

        $setup->writeEnvironment(['bot_token' => $slack->token('bot_token'), 'webhook_secret' => $secret]);

        spin(fn (): array => $configuration->api('apps.manifest.update', [
            'app_id' => $identity['app_id'],
            'manifest' => json_encode($this->withUrl($manifest, $url)),
        ], true), 'Verifying your webhook with Slack...');

        $setup->finish("@{$identity['user']} is live in {$identity['team']}.");
    }

    /**
     * @return array{user: string, team: string, app_id: string}|null
     */
    protected function identity(): ?array
    {
        if ($this->token('bot_token') === '') {
            return null;
        }

        try {
            $identity = $this->api('auth.test', [], true);
            $bot = $this->api('bots.info', ['bot' => $identity['bot_id'] ?? ''], true);
        } catch (HttpClientException|ConverseException) {
            return null;
        }

        return [
            'user' => (string) ($identity['user'] ?? ''),
            'team' => (string) ($identity['team'] ?? ''),
            'app_id' => (string) Arr::get($bot, 'bot.app_id'),
        ];
    }

    protected function askForConfigurationToken(): string
    {
        callout('Generate a Slack configuration token', [
            Element::numberedList([
                'Open '.Element::link('https://api.slack.com/apps', 'your Slack apps'),
                'Under Your App Configuration Tokens, choose Generate Token',
                'Paste the access token below. It is used once and never saved',
            ]),
        ]);

        return password(
            label: 'App configuration token',
            placeholder: 'xoxe.xoxp-...',
            required: true,
            validate: fn (string $token): ?string => Str::startsWith($token, 'xoxe.') ? null : 'Paste the access token starting with [xoxe.], not the refresh token.',
            transform: fn (string $token): string => trim($token),
        );
    }

    protected function askForBotToken(string $appId): string
    {
        callout('Install your Slack app', [
            Element::numberedList([
                'Open '.Element::link("https://api.slack.com/apps/{$appId}/install-on-team", 'the install page').' and install the app',
                'Paste the Bot User OAuth Token below',
            ]),
        ]);

        return password(
            label: 'Bot token',
            placeholder: 'xoxb-...',
            required: true,
            validate: fn (string $token): ?string => $this->botTokenError($token),
            transform: fn (string $token): string => trim($token),
        );
    }

    protected function botTokenError(string $token): ?string
    {
        if (! Str::startsWith($token, 'xoxb-')) {
            return 'A bot token starts with [xoxb-].';
        }

        return $this->withConfig(['bot_token' => $token])->identity() === null ? 'Slack rejected this token.' : null;
    }

    protected function askForSigningSecret(string $appId): string
    {
        callout('Copy your signing secret', [
            Element::numberedList([
                'Open '.Element::link("https://api.slack.com/apps/{$appId}/general", 'Basic Information'),
                'Show the Signing Secret and paste it below',
            ]),
        ]);

        return password(
            label: 'Signing secret',
            required: true,
            validate: fn (string $secret): ?string => preg_match('/^[a-f0-9]{32}$/', $secret) === 1 ? null : 'A signing secret is 32 hexadecimal characters.',
            transform: fn (string $secret): string => trim($secret),
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function manifest(string $name): array
    {
        return [
            'display_information' => ['name' => Str::limit(Str::headline($name), 35, '')],
            'features' => [
                'app_home' => ['home_tab_enabled' => false, 'messages_tab_enabled' => true, 'messages_tab_read_only_enabled' => false],
                'bot_user' => ['display_name' => Str::limit(Str::slug($name), 80, ''), 'always_online' => true],
                'agent_view' => ['agent_description' => 'The '.Str::headline($name).' bot.'],
            ],
            'oauth_config' => ['scopes' => ['bot' => static::SCOPES]],
            'settings' => [
                'event_subscriptions' => ['bot_events' => static::EVENTS],
                'interactivity' => ['is_enabled' => true],
                'org_deploy_enabled' => false,
                'socket_mode_enabled' => false,
                'token_rotation_enabled' => false,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed>
     */
    protected function withUrl(array $manifest, string $url): array
    {
        data_fill($manifest, 'settings.event_subscriptions.bot_events', static::EVENTS);
        data_fill($manifest, 'settings.interactivity.is_enabled', true);
        data_set($manifest, 'settings.event_subscriptions.request_url', $url);
        data_set($manifest, 'settings.interactivity.request_url', $url);

        if (Arr::has($manifest, 'features.slash_commands')) {
            data_set($manifest, 'features.slash_commands.*.url', $url);
        }

        return $manifest;
    }
}
