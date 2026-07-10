<?php

declare(strict_types=1);

namespace ZaberDev\Lock;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Manager;
use ZaberDev\Lock\Contracts\LockDriverContract;
use ZaberDev\Lock\Contracts\LockManagerContract;
use ZaberDev\Lock\Drivers\CacheLockDriver;
use ZaberDev\Lock\Drivers\DatabaseLockDriver;
use ZaberDev\Lock\Exceptions\LockDriverNotFoundException;
use ZaberDev\Lock\Support\PendingLock;

/**
 * Central manager responsible for resolving lock storage drivers and creating PendingLock builders.
 */
class LockManager extends Manager implements LockManagerContract
{
    /**
     * Get a lock driver instance by name.
     *
     * @param \UnitEnum|string|null $driver
     */
    public function driver($driver = null): LockDriverContract
    {
        try {
            /** @var LockDriverContract */
            return parent::driver($driver);
        } catch (\InvalidArgumentException $e) {
            throw LockDriverNotFoundException::make((string) $driver);
        }
    }

    /**
     * Get the default lock driver name from configuration.
     */
    public function getDefaultDriver(): string
    {
        return $this->config->get('locks.default', 'cache');
    }

    /**
     * Create the Cache lock driver instance.
     */
    protected function createCacheDriver(): LockDriverContract
    {
        $store = $this->config->get('locks.drivers.cache.store');
        $prefix = $this->config->get('locks.drivers.cache.prefix', 'lock:');

        $cacheRepository = $this->container->make('cache')->store($store);

        return new CacheLockDriver($cacheRepository, $prefix);
    }

    /**
     * Create the Database lock driver instance.
     */
    protected function createDatabaseDriver(): LockDriverContract
    {
        return new DatabaseLockDriver();
    }

    /**
     * Create a new PendingLock builder for the specified action and target.
     */
    public function for(string $action, Model|string|int|null $target = null): PendingLock
    {
        return new PendingLock($this, $action, $target);
    }

    /**
     * Alias for `for()` targeting an action directly.
     */
    public function on(string $action, Model|string|int|null $target = null): PendingLock
    {
        return $this->for($action, $target);
    }

    /**
     * Check whether an action is currently locked for the target.
     */
    public function isLocked(string $action, Model|string|int|null $target = null, ?string $driver = null): bool
    {
        $pending = $this->for($action, $target);

        if ($driver !== null && $driver !== '') {
            $pending->using($driver);
        }

        return $pending->isLocked();
    }

    /**
     * Immediately and forcibly release any existing lock for the action and target.
     */
    public function forceRelease(string $action, Model|string|int|null $target = null, ?string $driver = null): bool
    {
        $pending = $this->for($action, $target);

        if ($driver !== null && $driver !== '') {
            $pending->using($driver);
        }

        return $pending->forceRelease();
    }
}
