<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Exceptions;

use InvalidArgumentException;

/**
 * Exception thrown when an invalid or unconfigured lock driver is requested.
 */
class LockDriverNotFoundException extends InvalidArgumentException
{
    public static function make(string $driver): self
    {
        return new self(sprintf('Lock driver [%s] is not supported or configured.', $driver));
    }
}
