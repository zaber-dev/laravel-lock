<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Contracts;

use Illuminate\Database\Eloquent\Model;
use ZaberDev\Lock\Support\PendingLock;

/**
 * Interface representing the central lock manager.
 */
interface LockManagerContract
{
    /**
     * Get a lock driver instance by name.
     *
     * @param \UnitEnum|string|null $driver
     */
    public function driver($driver = null): LockDriverContract;

    /**
     * Create a new PendingLock fluent builder for the given action and optional target.
     */
    public function for(string $action, Model|string|int|null $target = null): PendingLock;

    /**
     * Alias for `for()` specifically designed for targeting an action directly on a model or identifier.
     */
    public function on(string $action, Model|string|int|null $target = null): PendingLock;

    /**
     * Check whether an action is currently locked for the target.
     */
    public function isLocked(string $action, Model|string|int|null $target = null, ?string $driver = null): bool;

    /**
     * Immediately and forcibly release any existing lock for the action and target.
     */
    public function forceRelease(string $action, Model|string|int|null $target = null, ?string $driver = null): bool;
}
