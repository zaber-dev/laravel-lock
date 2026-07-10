<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Events;

use ZaberDev\Lock\DTO\LockInfo;

/**
 * Event dispatched when an attempt to acquire a lock fails because it is already held by another owner.
 */
readonly class LockFailed
{
    public function __construct(
        public string $key,
        public string $owner,
        public ?LockInfo $existingLock = null,
    ) {}
}
