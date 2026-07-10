<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Events;

/**
 * Event dispatched when a lock is released.
 */
readonly class LockReleased
{
    public function __construct(
        public string $key,
        public ?string $owner = null,
        public bool $forced = false,
    ) {}
}
