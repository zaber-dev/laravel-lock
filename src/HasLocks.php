<?php

declare(strict_types=1);

namespace ZaberDev\Lock;

use Illuminate\Database\Eloquent\Relations\MorphMany;
use ZaberDev\Lock\Facades\Lock;
use ZaberDev\Lock\Models\LockModel;
use ZaberDev\Lock\Support\PendingLock;

/**
 * Trait allowing Eloquent models to easily check, acquire, and manage distributed locks targeting their instances.
 */
trait HasLocks
{
    /**
     * Create a new PendingLock builder targeting this model instance for the given action.
     */
    public function lock(string $action): PendingLock
    {
        return Lock::for($action, $this);
    }

    /**
     * Check whether an active lock currently exists for this action and model instance.
     */
    public function isLocked(string $action, ?string $driver = null): bool
    {
        $pending = $this->lock($action);

        if ($driver !== null && $driver !== '') {
            $pending->using($driver);
        }

        return $pending->isLocked();
    }

    /**
     * Immediately and forcibly release any existing lock for this action and model instance.
     */
    public function forceReleaseLock(string $action, ?string $driver = null): bool
    {
        $pending = $this->lock($action);

        if ($driver !== null && $driver !== '') {
            $pending->using($driver);
        }

        return $pending->forceRelease();
    }

    /**
     * Get the polymorphic relation for active database locks targeting this model instance.
     */
    public function locks(): MorphMany
    {
        return $this->morphMany(LockModel::class, 'target');
    }
}
