<?php

declare(strict_types=1);

namespace ZaberDev\Lock;

use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use ZaberDev\Lock\Contracts\LockManagerContract;
use ZaberDev\Lock\Http\Middleware\RequireLock;

/**
 * Service provider bootstrapping configuration, migrations, middleware, and container bindings for Laravel Lock.
 */
class LockServiceProvider extends ServiceProvider
{
    /**
     * Register services in the IoC container.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/locks.php', 'locks');

        $this->app->singleton(LockManagerContract::class, static function ($app) {
            return new LockManager($app);
        });

        $this->app->alias(LockManagerContract::class, LockManager::class);
        $this->app->alias(LockManagerContract::class, 'lock');
    }

    /**
     * Bootstrap package services, publish configs, migrations, and register middleware.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/locks.php' => config_path('locks.php'),
            ], 'locks-config');

            $this->publishes([
                __DIR__ . '/../database/migrations/create_locks_table.php.stub' => $this->getMigrationFileName('create_locks_table.php'),
            ], 'locks-migrations');

            $this->publishes([
                __DIR__ . '/../resources/boost/skills/laravel-lock' => $this->app->basePath('.ai/skills/laravel-lock'),
            ], ['locks-skill', 'locks-boost-skills']);

            $this->autoPublishBoostSkill();
        }

        $this->registerMiddleware();
    }

    /**
     * Register the route middleware alias with the router.
     */
    protected function registerMiddleware(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);

        if (method_exists($router, 'aliasMiddleware')) {
            $router->aliasMiddleware('lock', RequireLock::class);
        }
    }

    /**
     * Automatically publish or synchronize the package AI skill when Laravel Boost is installed.
     */
    protected function autoPublishBoostSkill(): void
    {
        $boostDetected = class_exists(\Laravel\Boost\BoostServiceProvider::class)
            || is_dir($this->app->basePath('.ai/skills'));

        if (! $boostDetected) {
            return;
        }

        $source = __DIR__ . '/../resources/boost/skills/laravel-lock';
        $destination = $this->app->basePath('.ai/skills/laravel-lock');

        if (is_dir($source) && ! is_dir($destination)) {
            $this->app['files']->copyDirectory($source, $destination);
        }
    }

    /**
     * Determine the timestamped migration file name for publishing.
     */
    protected function getMigrationFileName(string $migrationFileName): string
    {
        $timestamp = date('Y_m_d_His');

        return database_path("migrations/{$timestamp}_{$migrationFileName}");
    }
}
