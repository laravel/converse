<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Exceptions\UnsupportedCapabilityException;
use Laravel\Converse\Markdown;
use Laravel\Converse\Thread;

abstract class Action
{
    /**
     * @template TDriver of Driver
     *
     * @param  class-string<TDriver>  $contract
     * @return TDriver
     */
    protected function driverFor(Thread $thread, string $contract): Driver
    {
        return $this->optionalDriverFor($thread, $contract)
            ?? throw UnsupportedCapabilityException::for($thread->connection(), Capability::tryFromContract($contract) ?? $contract);
    }

    /**
     * @template TDriver of Driver
     *
     * @param  class-string<TDriver>  $contract
     * @return TDriver|null
     */
    protected function optionalDriverFor(Thread $thread, string $contract): ?Driver
    {
        return $thread->driver() instanceof $contract ? $thread->driver() : null;
    }

    protected function textFor(Card|Markdown|string $content): string
    {
        return $content instanceof Card ? $content->fallbackText() : (string) $content;
    }
}
