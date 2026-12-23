<?php

namespace Nikba\Nine;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\ServiceProvider;

final class NineServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/nine.php', 'nine');
        $this->app->bind(Client::class, fn ($app) => new Client($app->make(Factory::class), $app['config']['nine']));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/nine.php' => config_path('nine.php')], 'nine-config');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'nine-migrations');
            $this->commands([InspectCommand::class]);
        }
    }
}
