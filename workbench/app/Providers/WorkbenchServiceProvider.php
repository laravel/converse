<?php

namespace Workbench\App\Providers;

use Illuminate\Support\ServiceProvider;

class WorkbenchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/converse-demo.php', 'converse.demo');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom([
            __DIR__.'/../../../database/migrations',
            __DIR__.'/../../../vendor/laravel/ai/database/migrations',
        ]);

        require __DIR__.'/../../routes/bot.php';
    }
}
