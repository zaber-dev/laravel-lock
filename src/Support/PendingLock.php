<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Support;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use ZaberDev\Lock\Contracts\Lockable;
use ZaberDev\Lock\Contracts\LockDriverContract;
use ZaberDev\Lock\Contracts\LockManagerContract;
use ZaberDev\Lock\DTO\LockInfo;
use ZaberDev\Lock\Events\LockAcquired;
use ZaberDev\Lock\Events\LockFailed;
use ZaberDev\Lock\Events\LockReleased;
use ZaberDev\Lock\Exceptions\LockAcquisitionException;

/**
 * Fluent builder and inspector for managing a specific distributed lock instance.
 */
class PendingLock
{
    /**
     * @var string|null
     */
    protected ?string $driver = null;

    /**
     * @var string|null
     */
    protected ?string $ownerToken = null;

    /**
     * @var int
     */
    protected int $ttlSeconds = 60;

    /**
     * Create a new pending lock instance.
     */
    public function __construct(
        protected LockManagerContract $manager,
        protected string $action,
        protected mixed $target = null,
        ?string $driver = null,
    ) {
        $this->driver = $driver;
    }

    /**
     * Specify the lock storage driver to use.
     */
    public function using(string $driver): self
    {
        $this->driver = $driver;

        return $this;
    }

    /**
     * Set a specific unique token representing the owner of this lock.
     */
    public function owner(string $ownerToken): self
    {
        $this->ownerToken = $ownerToken;

        return $this;
    }

    /**
     * Get or generate the unique owner token for this lock builder instance.
     */
    public function getOwnerToken(): string
    {
        if ($this->ownerToken === null) {
            $this->ownerToken = (string) Str::uuid();
        }

        return $this->ownerToken;
    }

    /**
     * Set the time-to-live expiration duration of the lock in seconds.
     */
    public function ttl(int $seconds): self
    {
        $this->ttlSeconds = max(1, $seconds);

        return $this;
    }

    /**
     * Set the time-to-live expiration duration of the lock in seconds.
     */
    public function forSeconds(int $seconds): self
    {
        return $this->ttl($seconds);
    }

    /**
     * Set the time-to-live expiration duration of the lock in minutes.
     */
    public function forMinutes(int $minutes): self
    {
        return $this->ttl($minutes * 60);
    }

    /**
     * Attempt to acquire the lock for the configured TTL duration.
     * Optionally wait up to $blockSeconds if the lock is currently held.
     */
    public function acquire(?int $blockSeconds = null): bool
    {
        $driver = $this->getDriver();
        $key = $this->resolveKey();
        $owner = $this->getOwnerToken();

        $targetType = $this->target instanceof Model ? $this->target->getMorphClass() : (is_object($this->target) ? get_class($this->target) : null);
        $targetId = $this->target instanceof Model ? $this->target->getKey() : (is_scalar($this->target) ? $this->target : null);

        $acquired = $driver->acquire($key, $owner, $this->ttlSeconds, $blockSeconds, $this->action, $targetType, $targetId);

        if ($acquired) {
            $info = $driver->get($key);
            $expiresAt = $info?->expiresAt ?? CarbonImmutable::now()->addSeconds($this->ttlSeconds);

            $this->dispatchEvent(new LockAcquired($key, $owner, $this->ttlSeconds, $expiresAt, $info));
        } else {
            $existing = $driver->get($key);
            $this->dispatchEvent(new LockFailed($key, $owner, $existing));
        }

        return $acquired;
    }

    /**
     * Release the lock if currently held by our owner token.
     */
    public function release(): bool
    {
        $driver = $this->getDriver();
        $key = $this->resolveKey();
        $owner = $this->getOwnerToken();

        $released = $driver->release($key, $owner);

        if ($released) {
            $this->dispatchEvent(new LockReleased($key, $owner, false));
        }

        return $released;
    }

    /**
     * Forcibly release the lock regardless of who currently owns it.
     */
    public function forceRelease(): bool
    {
        $driver = $this->getDriver();
        $key = $this->resolveKey();

        $released = $driver->forceRelease($key);

        if ($released) {
            $this->dispatchEvent(new LockReleased($key, $this->ownerToken, true));
        }

        return $released;
    }

    /**
     * Refresh or extend the expiration duration of our held lock.
     */
    public function refresh(?int $seconds = null): bool
    {
        $driver = $this->getDriver();
        $key = $this->resolveKey();
        $owner = $this->getOwnerToken();
        $duration = $seconds ?? $this->ttlSeconds;

        return $driver->refresh($key, $owner, $duration);
    }

    /**
     * Check whether an active lock currently exists for this key.
     */
    public function isLocked(): bool
    {
        $info = $this->info();

        return $info !== null && $info->isValid();
    }

    /**
     * Check whether the active lock is currently owned by our builder's owner token.
     */
    public function isOwnedByCurrent(): bool
    {
        $info = $this->info();

        return $info !== null && $info->isOwnedBy($this->getOwnerToken());
    }

    /**
     * Retrieve the active LockInfo data transfer object if the lock exists.
     */
    public function info(): ?LockInfo
    {
        return $this->getDriver()->get($this->resolveKey());
    }

    /**
     * Get the remaining duration of the lock in seconds (0 if unlocked or expired).
     */
    public function remaining(): int
    {
        return $this->info()?->remainingSeconds() ?? 0;
    }

    /**
     * Enforce lock ownership or availability, throwing a LockAcquisitionException if locked by someone else.
     *
     * @throws LockAcquisitionException
     */
    public function enforce(?string $message = null): self
    {
        if ($this->isLocked() && ! $this->isOwnedByCurrent()) {
            throw new LockAcquisitionException($this->info(), $this->resolveKey(), $message);
        }

        return $this;
    }

    /**
     * Execute a callback safely inside an acquired lock, releasing it automatically upon completion or error.
     *
     * @template T
     * @param Closure(): T $callback
     * @param int|null $ttlSeconds
     * @param int|null $blockSeconds
     * @return T
     *
     * @throws LockAcquisitionException
     */
    public function block(Closure $callback, ?int $ttlSeconds = null, ?int $blockSeconds = null): mixed
    {
        if ($ttlSeconds !== null) {
            $this->ttl($ttlSeconds);
        }

        if (! $this->acquire($blockSeconds)) {
            throw new LockAcquisitionException($this->info(), $this->resolveKey());
        }

        try {
            return $callback();
        } finally {
            $this->release();
        }
    }

    /**
     * Resolve the storage key uniquely identifying this action and target combination.
     */
    public function resolveKey(): string
    {
        if ($this->target === null) {
            return $this->action;
        }

        if ($this->target instanceof Lockable) {
            return $this->action . ':' . $this->target->getLockTargetIdentifier();
        }

        if ($this->target instanceof Model) {
            $type = str_replace('\\', '_', $this->target->getMorphClass());
            return $this->action . ':' . $type . ':' . $this->target->getKey();
        }

        return $this->action . ':' . (string) $this->target;
    }

    /**
     * Resolve the active storage driver instance.
     */
    protected function getDriver(): LockDriverContract
    {
        return $this->manager->driver($this->driver);
    }

    /**
     * Determine if lock events should be dispatched based on config.
     */
    protected function shouldDispatchEvents(): bool
    {
        return (bool) config('locks.events.dispatch', true);
    }

    /**
     * Helper to safely dispatch events if enabled.
     */
    protected function dispatchEvent(object $event): void
    {
        if ($this->shouldDispatchEvents() && class_exists(Event::class)) {
            Event::dispatch($event);
        }
    }
}
