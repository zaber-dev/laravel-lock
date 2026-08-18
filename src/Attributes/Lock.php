<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Attributes;

use Attribute;

/**
 * Declarative PHP attribute that wires an Eloquent model's lifecycle events to automatic lock
 * acquisition and release, backed by the same drivers, TTLs, and events as the rest of the package.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class Lock
{
    /**
     * @param string|null $action Explicit lock action name. When null, it is derived per-event from
     *                            the canonical verb (e.g. "update", "delete", "create", "save",
     *                            "restore", "forceDelete") rather than the raw Eloquent event name.
     * @param array<int, string> $on Eloquent "ing" lifecycle events that trigger acquisition. Defaults
     *                                to events where the primary key is already known ("updating",
     *                                "deleting"). "creating"/"saving"/"restoring"/"forceDeleting" are
     *                                opt-in only since some fire before the model has an ID.
     * @param int $ttl Lock time-to-live in seconds.
     * @param string|null $driver Storage driver override (null uses the package's configured default).
     * @param int|null $block Seconds to block waiting for the lock (null fails fast without waiting).
     * @param bool $throw Throw LockAcquisitionException when acquisition fails (true, default), or
     *                     silently cancel the Eloquent operation by returning false (false).
     */
    public function __construct(
        public readonly ?string $action = null,
        public readonly array $on = ['updating', 'deleting'],
        public readonly int $ttl = 60,
        public readonly ?string $driver = null,
        public readonly ?int $block = null,
        public readonly bool $throw = true,
    ) {}
}
