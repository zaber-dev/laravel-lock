<?php

declare(strict_types=1);

namespace ZaberDev\Lock\DTO;

use Carbon\CarbonImmutable;

/**
 * Immutable Data Transfer Object representing an active lock instance in storage.
 */
readonly class LockInfo
{
    /**
     * @param string $key The unique storage identifier of the lock.
     * @param string $owner The unique token identifying who acquired this lock.
     * @param CarbonImmutable $expiresAt The exact datetime when this lock will automatically expire.
     * @param CarbonImmutable $createdAt The exact datetime when this lock was acquired.
     * @param string|null $targetType Polymorphic entity class or type name if applicable.
     * @param string|int|null $targetId Polymorphic entity ID if applicable.
     */
    public function __construct(
        public string $key,
        public string $owner,
        public CarbonImmutable $expiresAt,
        public CarbonImmutable $createdAt,
        public ?string $targetType = null,
        public string|int|null $targetId = null,
    ) {}

    /**
     * Check if the lock has not yet expired.
     */
    public function isValid(): bool
    {
        return CarbonImmutable::now()->isBefore($this->expiresAt);
    }

    /**
     * Check if the lock has expired.
     */
    public function isExpired(): bool
    {
        return ! $this->isValid();
    }

    /**
     * Get the remaining duration of the lock in seconds (0 if expired).
     */
    public function remainingSeconds(): int
    {
        $diff = (int) CarbonImmutable::now()->diffInSeconds($this->expiresAt, false);

        return max(0, $diff);
    }

    /**
     * Determine whether the given owner token currently owns this lock.
     */
    public function isOwnedBy(string $ownerToken): bool
    {
        return hash_equals($this->owner, $ownerToken);
    }
}
