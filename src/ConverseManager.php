<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Support\MultipleInstanceManager;
use Laravel\Converse\Drivers\Slack\SlackDriver;
use Laravel\Converse\Drivers\Telegram\TelegramDriver;
use Laravel\Converse\Drivers\Terminal\TerminalDriver;
use Laravel\Converse\Exceptions\InvalidConnectionException;

class ConverseManager extends MultipleInstanceManager
{
    /** @var array<string, string> */
    protected const array TERMINAL = ['driver' => 'terminal'];

    public function getDefaultInstance(): never
    {
        throw new InvalidConnectionException('Converse does not support a default connection. Request one by name.');
    }

    /**
     * @param  string  $name
     */
    public function setDefaultInstance($name): never
    {
        throw new InvalidConnectionException('Converse does not support a default connection.');
    }

    /**
     * @param  string  $name
     * @return array<string, mixed>
     */
    public function getInstanceConfig($name): array
    {
        $config = $this->config->get("converse.connections.{$name}", $name === TerminalDriver::CONNECTION ? static::TERMINAL : null);

        if (! is_array($config)) {
            throw new InvalidConnectionException("Converse connection [{$name}] is not defined.");
        }

        return ['name' => $name] + $config;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function createSlackDriver(array $config): SlackDriver
    {
        return new SlackDriver($config);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function createTelegramDriver(array $config): TelegramDriver
    {
        return new TelegramDriver($config);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function createTerminalDriver(array $config): TerminalDriver
    {
        return new TerminalDriver($config);
    }
}
