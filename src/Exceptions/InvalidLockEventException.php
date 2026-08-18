<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Exceptions;

use InvalidArgumentException;

/**
 * Exception thrown when a #[Lock] attribute declares an unsupported Eloquent lifecycle event.
 */
class InvalidLockEventException extends InvalidArgumentException
{
    /**
     * @param array<int, string> $supportedEvents
     */
    public static function make(string $event, string $model, array $supportedEvents): self
    {
        return new self(sprintf(
            'Invalid Eloquent lifecycle event [%s] specified in #[Lock] attribute on model [%s]. Supported events: %s.',
            $event,
            $model,
            implode(', ', $supportedEvents),
        ));
    }
}
