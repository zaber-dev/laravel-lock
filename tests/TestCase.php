<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use ZaberDev\Lock\LockServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            LockServiceProvider::class,
        ];
    }

    protected function getPackageAliases($app): array
    {
        return [
            'Lock' => \ZaberDev\Lock\Facades\Lock::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testbench');
        $app['config']->set('database.connections.testbench', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        $app['config']->set('locks.default', 'cache');
        $app['config']->set('locks.drivers.cache.store', 'array');
        $app['config']->set('locks.drivers.database.table', 'locks');
    }

    protected function defineDatabaseMigrations(): void
    {
        $migration = require __DIR__ . '/../database/migrations/create_locks_table.php.stub';
        $migration->up();
    }
}
