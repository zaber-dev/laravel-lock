<?php

declare(strict_types=1);

namespace ZaberDev\Lock;

use Illuminate\Database\Eloquent\Relations\MorphMany;
use ReflectionClass;
use ZaberDev\Lock\Attributes\Lock as LockAttribute;
use ZaberDev\Lock\Exceptions\InvalidLockEventException;
use ZaberDev\Lock\Exceptions\LockAcquisitionException;
use ZaberDev\Lock\Facades\Lock;
use ZaberDev\Lock\Models\LockModel;
use ZaberDev\Lock\Support\PendingLock;

/**
 * Trait allowing Eloquent models to easily check, acquire, and manage distributed locks targeting their instances.
 *
 * Also supports declaring #[Lock] attributes on the model class to automatically acquire and release
 * locks around Eloquent lifecycle events (e.g. updating/deleting) without any manual acquire/release calls.
 */
trait HasLocks
{
    /**
     * Maps each supported "ing" lifecycle event to its paired "ed" event and default action name.
     */
    private const LOCK_EVENT_MAP = [
        'creating' => ['after' => 'created', 'action' => 'create'],
        'saving' => ['after' => 'saved', 'action' => 'save'],
        'updating' => ['after' => 'updated', 'action' => 'update'],
        'deleting' => ['after' => 'deleted', 'action' => 'delete'],
        'restoring' => ['after' => 'restored', 'action' => 'restore'],
        'forceDeleting' => ['after' => 'forceDeleted', 'action' => 'forceDelete'],
    ];

    /**
     * Owner tokens for locks acquired via #[Lock] attributes, keyed by "{event}:{action}".
     *
     * @var array<string, string>
     */
    protected array $lockAttributeOwners = [];

    /**
     * Create a new PendingLock builder targeting this model instance for the given action.
     */
    public function lock(string $action): PendingLock
    {
        return Lock::for($action, $this);
    }

    /**
     * Check whether an active lock currently exists for this action and model instance.
     */
    public function isLocked(string $action, ?string $driver = null): bool
    {
        $pending = $this->lock($action);

        if ($driver !== null && $driver !== '') {
            $pending->using($driver);
        }

        return $pending->isLocked();
    }

    /**
     * Immediately and forcibly release any existing lock for this action and model instance.
     */
    public function forceReleaseLock(string $action, ?string $driver = null): bool
    {
        $pending = $this->lock($action);

        if ($driver !== null && $driver !== '') {
            $pending->using($driver);
        }

        return $pending->forceRelease();
    }

    /**
     * Get the polymorphic relation for active database locks targeting this model instance.
     */
    public function locks(): MorphMany
    {
        return $this->morphMany(LockModel::class, 'target');
    }

    /**
     * Scan the model class for #[Lock] attributes and register their lifecycle event listeners.
     *
     * Laravel automatically invokes boot{TraitName}() for every trait used by a booting model.
     */
    public static function bootHasLocks(): void
    {
        foreach ((new ReflectionClass(static::class))->getAttributes(LockAttribute::class) as $attribute) {
            static::registerLockAttribute($attribute->newInstance());
        }
    }

    /**
     * Register acquire/release event listeners for a single #[Lock] attribute instance.
     */
    protected static function registerLockAttribute(LockAttribute $config): void
    {
        foreach ($config->on as $event) {
            if (! array_key_exists($event, self::LOCK_EVENT_MAP)) {
                throw InvalidLockEventException::make($event, static::class, array_keys(self::LOCK_EVENT_MAP));
            }

            $meta = self::LOCK_EVENT_MAP[$event];
            $action = $config->action ?? $meta['action'];

            static::registerModelEvent($event, function (self $model) use ($config, $event, $action) {
                return $model->acquireLockAttributeLock($config, $event, $action);
            });

            static::registerModelEvent($meta['after'], function (self $model) use ($config, $event, $action) {
                $model->releaseLockAttributeLock($config, $event, $action);
            });
        }
    }

    /**
     * Attempt to acquire the lock declared by a #[Lock] attribute for the given event.
     *
     * Must return null (not true) on success: Eloquent's "ing" events halt on the first non-null
     * listener response, so returning true here would silently skip every other listener registered
     * on this event (other traits, Observers, or the application's own event closures).
     */
    protected function acquireLockAttributeLock(LockAttribute $config, string $event, string $action): ?bool
    {
        $pending = $this->lock($action)->ttl($config->ttl);

        if ($config->driver !== null) {
            $pending->using($config->driver);
        }

        if ($pending->acquire($config->block)) {
            $this->lockAttributeOwners[$event . ':' . $action] = $pending->getOwnerToken();

            return null;
        }

        if ($config->throw) {
            throw new LockAcquisitionException($pending->info(), $pending->resolveKey());
        }

        return false;
    }

    /**
     * Release the lock previously acquired by a #[Lock] attribute for the given event, if any.
     */
    protected function releaseLockAttributeLock(LockAttribute $config, string $event, string $action): void
    {
        $key = $event . ':' . $action;
        $owner = $this->lockAttributeOwners[$key] ?? null;

        if ($owner === null) {
            return;
        }

        unset($this->lockAttributeOwners[$key]);

        $pending = $this->lock($action)->owner($owner);

        if ($config->driver !== null) {
            $pending->using($config->driver);
        }

        $pending->release();
    }
}
