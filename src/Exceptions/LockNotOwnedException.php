<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Exceptions;

use RuntimeException;

/**
 * Exception thrown when attempting to release or refresh a lock owned by another worker or process.
 */
class LockNotOwnedException extends RuntimeException
{
    public function __construct(string $key, string $providedOwner, ?string $actualOwner = null)
    {
        $msg = sprintf(
            'Cannot release or refresh lock [%s]: owned by [%s], but token provided was [%s].',
            $key,
            $actualOwner ?? 'another worker',
            $providedOwner
        );

        parent::__construct($msg, 403);
    }
}
