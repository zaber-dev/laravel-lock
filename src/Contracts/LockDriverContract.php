<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Contracts;

use ZaberDev\Lock\DTO\LockInfo;

/**
 * Interface defining the storage operations required for any lock driver.
 */
interface LockDriverContract
{
    /**
     * Retrieve the active lock information for the given key, if it exists and has not expired.
     */
    public function get(string $key): ?LockInfo;

    /**
     * Attempt to acquire a lock for the given key and owner for the specified duration in seconds.
     * Optionally block/wait up to $blockSeconds before giving up.
     */
    public function acquire(string $key, string $owner, int $seconds = 60, ?int $blockSeconds = null, ?string $action = null, ?string $targetType = null, string|int|null $targetId = null): bool;

    /**
     * Release the lock for the given key if owned by the specified owner token.
     * If $owner is null, releases the lock only if verified or forced.
     */
    public function release(string $key, ?string $owner = null): bool;

    /**
     * Refresh/extend the expiration time of an existing lock owned by $owner.
     */
    public function refresh(string $key, string $owner, int $seconds): bool;

    /**
     * Forcibly release a lock regardless of who currently owns it.
     */
    public function forceRelease(string $key): bool;

    /**
     * Remove all locks from storage, optionally filtered by prefix.
     */
    public function flush(?string $prefix = null): int;
}
