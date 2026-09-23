<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Laravel\Converse\Drivers\Web\WebDriver;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Facades\Converse;

it('is resolved for connections using the web driver', function (): void {
    $driver = Converse::connection('web');

    expect($driver)->toBeInstanceOf(WebDriver::class)
        ->and($driver->connection())->toBe('web')
        ->and($driver->platform())->toBe('web')
        ->and($driver->verify(Request::create('/converse/support/web', 'POST')))->toBeFalse()
        ->and($driver->events(['text' => 'hi']))->toBe([]);
});

it('cannot send outside a browser turn', function (): void {
    Converse::connection('web')->createMessage(threadId('web'), 'Hi');
})->throws(DriverException::class, 'Connection [web] only answers inside a browser turn.');
