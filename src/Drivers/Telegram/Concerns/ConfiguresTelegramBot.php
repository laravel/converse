<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Telegram\Concerns;

use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Setup;
use Laravel\Prompts\Elements\Element;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\password;

trait ConfiguresTelegramBot
{
    public function setup(Setup $setup): void
    {
        $current = $this->currentUsername();
        $telegram = $current !== null && confirm("Keep using @{$current}?", hint: 'Choose no to connect a different bot.')
            ? $this
            : $this->withConfig(['bot_token' => $this->askForToken()]);
        $username = $telegram->username();
        $url = $setup->webhookUrl();

        $setup->writeEnvironment([
            'bot_token' => $telegram->token('bot_token'),
            'bot_username' => $username,
            'webhook_secret' => $setup->webhookSecret(),
        ]);

        $telegram->api('setWebhook', [
            'url' => $url,
            'secret_token' => $setup->webhookSecret(),
            'allowed_updates' => static::UPDATES,
        ]);

        $setup->finish("@{$username} is ready.", 'Send it a message to try it.');
    }

    protected function askForToken(): string
    {
        callout('Create your Telegram bot', [
            Element::numberedList([
                'Message '.Element::link('https://t.me/BotFather', '@BotFather').' in Telegram',
                'Send `/newbot` and choose a name and username',
                'Paste the token it replies with below',
            ]),
        ]);

        return password(
            label: 'Bot token',
            placeholder: '123456789:AAH...',
            required: true,
            validate: fn (string $token): ?string => $this->tokenError($token),
            transform: fn (string $token): string => trim($token),
        );
    }

    protected function currentUsername(): ?string
    {
        if ($this->token('bot_token') === '') {
            return null;
        }

        try {
            return $this->username();
        } catch (DriverRequestException) {
            return null;
        }
    }

    protected function tokenError(string $token): ?string
    {
        if (preg_match('/^\d+:[\w-]+$/', $token) !== 1) {
            return 'A bot token looks like [123456789:AAH...].';
        }

        try {
            $this->withConfig(['bot_token' => $token])->username();
        } catch (DriverRequestException) {
            return 'Telegram rejected this token.';
        }

        return null;
    }

    protected function username(): string
    {
        return (string) ($this->api('getMe', [])['username'] ?? '');
    }
}
