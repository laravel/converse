<?php

declare(strict_types=1);

use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Converse\ConverseServiceProvider;
use Laravel\Converse\Exceptions\ConverseException;
use Laravel\Converse\Facades\Converse;

it('merges the default driver, storage, cache, queue, processing, callback, and schedule config', function (): void {
    expect(config('converse.connections.slack.driver'))->toBe('slack')
        ->and(config('converse.connections.telegram.driver'))->toBe('telegram')
        ->and(config('converse.connections.telegram'))->toHaveKey('bot_username', null)
        ->and(config('converse.cache.store'))->toBeNull()
        ->and(config('converse.storage.connection'))->toBeNull()
        ->and(config('converse.queue.connection'))->toBeNull()
        ->and(config('converse.processing.debounce'))->toBe(0)
        ->and(config('converse.processing.timeout'))->toBe(60)
        ->and(config('converse.processing.lock_ttl'))->toBe(90)
        ->and(config('converse.processing.lock_wait'))->toBe(60)
        ->and(config('converse.processing.approval_ttl'))->toBe(3600)
        ->and(config('converse.callbacks.signing_secret'))->toBe('')
        ->and(config('converse.callbacks.ttl'))->toBe(2592000)
        ->and(config('converse.callbacks.tries'))->toBe(3)
        ->and(config('converse.callbacks.queue.connection'))->toBeNull()
        ->and(config('converse.schedules.enabled'))->toBeTrue()
        ->and(config('converse.schedules.timezone'))->toBeNull()
        ->and(config('converse.agent'))->toBeNull();
});

it('keeps package defaults for nested keys the published config omits', function (): void {
    config()->set('converse.processing', ['debounce' => 5]);

    $this->app->register(new ConverseServiceProvider($this->app), true);

    expect(config('converse.processing.debounce'))->toBe(5)
        ->and(config('converse.processing.timeout'))->toBe(60)
        ->and(config('converse.processing.lock_ttl'))->toBe(90)
        ->and(config('converse.processing.lock_wait'))->toBe(60)
        ->and(config('converse.processing.approval_ttl'))->toBe(3600);
});

it('registers the webhook route under a name the application can resolve without refreshing its routes', function (): void {
    Route::setRoutes(new RouteCollection);

    $this->app->register(new ConverseServiceProvider($this->app), true);

    $route = Route::getRoutes()->getByName('converse.webhook');

    expect($route)->not->toBeNull()
        ->and($route->uri())->toBe('converse/{bot}/{connection}')
        ->and($route->methods())->toContain('POST')
        ->and(Route::getRoutes()->getByName('converse.web.send'))->not->toBeNull()
        ->and(Route::getRoutes()->getByName('converse.web.stream'))->not->toBeNull()
        ->and(Route::getRoutes()->getByName('converse.web.cancel'))->not->toBeNull();
});

it('registers the publishable config and routes stub', function (): void {
    expect(ServiceProvider::$publishGroups)->toHaveKeys(['converse-config', 'converse-bots']);
});

it('loads bot definitions from routes/bot.php broadcasting-style', function (): void {
    $provider = new ConverseServiceProvider(app());

    File::put(base_path('routes/bot.php'), <<<'PHP'
    <?php

    Laravel\Converse\Facades\Converse::bot('from-routes-file')->connection('telegram');
    PHP);

    try {
        $provider->boot();

        expect(Converse::has('from-routes-file'))->toBeTrue();
    } finally {
        File::delete(base_path('routes/bot.php'));
    }
});

it('refuses to boot a web connection with a transport it does not know', function (): void {
    config()->set('converse.connections.web.transport', 'websocket');

    new ConverseServiceProvider($this->app)->boot();
})->throws(ConverseException::class, 'Web connection [web] has an unsupported transport [websocket]. Use [stream] or [poll].');

it('leaves the webhook route to the route cache when the application has one', function (): void {
    $this->app->instance('routes.cached', true);

    Route::setRoutes(new RouteCollection);

    new ConverseServiceProvider($this->app)->boot();

    expect(Route::getRoutes()->getRoutes())->toBeEmpty();
});
