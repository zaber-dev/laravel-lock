<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Contracts;

/**
 * Interface for entities that can act as lock targets.
 */
interface Lockable
{
    /**
     * Get the unique string identifier representing this entity when acquiring a lock.
     */
    public function getLockTargetIdentifier(): string;
}
