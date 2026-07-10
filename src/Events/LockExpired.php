<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Events;

/**
 * Event dispatched when an expired lock is encountered and pruned/cleaned automatically.
 */
readonly class LockExpired
{
    public function __construct(
        public string $key,
        public string $owner,
    ) {}
}
