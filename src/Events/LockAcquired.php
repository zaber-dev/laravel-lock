<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Events;

use Carbon\CarbonImmutable;
use ZaberDev\Lock\DTO\LockInfo;

/**
 * Event dispatched when a lock is successfully acquired.
 */
readonly class LockAcquired
{
    public function __construct(
        public string $key,
        public string $owner,
        public int $seconds,
        public CarbonImmutable $expiresAt,
        public ?LockInfo $info = null,
    ) {}
}
