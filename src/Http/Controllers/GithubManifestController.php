<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers;

use Illuminate\Http\Request;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Drivers\Github\GithubDriver;
use Symfony\Component\HttpFoundation\Response;

class GithubManifestController
{
    public function __construct(protected BotRegistrar $registrar) {}

    public function __invoke(Request $request, string $bot, string $connection, string $state): Response
    {
        abort_unless($this->registrar->has($bot) && $this->registrar->get($bot)->hasConnection($connection), 404);

        $driver = $this->registrar->connection($connection);

        abort_unless($driver instanceof GithubDriver, 404);

        return $driver->manifestResponse($request, $state);
    }
}
