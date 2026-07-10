<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Facades;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;
use ZaberDev\Lock\Contracts\LockDriverContract;
use ZaberDev\Lock\Contracts\LockManagerContract;
use ZaberDev\Lock\Support\PendingLock;

/**
 * Facade providing static access to the central LockManager.
 *
 * @method static LockDriverContract driver(string|null $driver = null)
 * @method static PendingLock for(string $action, Model|string|int|null $target = null)
 * @method static PendingLock on(string $action, Model|string|int|null $target = null)
 * @method static bool isLocked(string $action, Model|string|int|null $target = null, ?string $driver = null)
 * @method static bool forceRelease(string $action, Model|string|int|null $target = null, ?string $driver = null)
 *
 * @see \ZaberDev\Lock\LockManager
 */
class Lock extends Facade
{
    /**
     * Get the registered name of the component in the IoC container.
     */
    protected static function getFacadeAccessor(): string
    {
        return LockManagerContract::class;
    }
}
