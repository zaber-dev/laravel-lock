<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Exceptions;

use RuntimeException;
use ZaberDev\Lock\DTO\LockInfo;

/**
 * Exception thrown when a requested lock cannot be acquired within the designated timeout.
 */
class LockAcquisitionException extends RuntimeException
{
    /**
     * @param LockInfo|null $lockInfo Active lock details if available.
     * @param string|null $key Lock key.
     * @param string|null $message Custom error message.
     */
    public function __construct(
        public readonly ?LockInfo $lockInfo = null,
        public readonly ?string $key = null,
        ?string $message = null,
    ) {
        $resolvedKey = $key ?: ($lockInfo?->key ?? 'unknown');
        $msg = $message ?? sprintf('Failed to acquire lock for key [%s]. Action is currently locked or being processed.', $resolvedKey);

        parent::__construct($msg, 423);
    }
}
