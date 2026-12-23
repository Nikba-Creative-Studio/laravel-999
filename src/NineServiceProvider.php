<?php

namespace Nikba\Nine;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\ServiceProvider;

final class NineServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/nine.php', 'nine');
        $this->app->bindIf(SyncAdapter::class, function ($app) {
            $adapter = $app['config']->get('nine.adapter');
            if (! is_string($adapter) || ! is_subclass_of($adapter, SyncAdapter::class)) {
                throw new \LogicException('Set NINE_ADAPTER to a class implementing Nikba\Nine\SyncAdapter');
            }

            return $app->make($adapter);
        });
        $this->app->bind(Client::class, fn ($app) => new Client(
            $app->make(Factory::class),
            $app['config']['nine'],
            $app['cache']->store($app['config']->get('nine.cache_store')),
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/nine.php' => config_path('nine.php')], 'nine-config');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'nine-migrations');
            $skill = __DIR__.'/../skills/laravel-999';
            $this->publishes([$skill => base_path('.agents/skills/laravel-999')], 'nine-skill-codex');
            $this->publishes([$skill.'/SKILL.md' => base_path('.claude/skills/laravel-999/SKILL.md')], 'nine-skill-claude');
            $this->commands([InspectCommand::class, ImportCommand::class, SyncCommand::class, HistoryCommand::class]);
        }
    }
}
