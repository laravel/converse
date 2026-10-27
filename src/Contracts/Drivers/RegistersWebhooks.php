<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

interface RegistersWebhooks extends Driver
{
    public function registerWebhook(string $url): void;
}
