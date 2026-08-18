# Learn: Building Application-Level Distributed Locks in Laravel

Welcome to the architectural learning guide for **Laravel Lock** (`zaber-dev/laravel-lock`). Whether you are evaluating this package for your enterprise application or studying modern Laravel package engineering for GitHub Community Exchange, this document provides a deep dive into the design patterns, abstractions, and developer ergonomics behind the project.

---

## 1. Core Architectural Goals

When building **Laravel Lock**, we aimed to solve several historical problems with distributed mutual exclusion and locking:
1. **Coupling to a Single Storage Engine**: Some applications require lock persistence beyond volatile cache storage. Laravel Lock provides interchangeable cache and database drivers so developers can choose the storage model that best fits their consistency and durability requirements.
2. **Missing Owner Tracking & Token Collision**: Without strict ownership verification, a slow worker thread whose lock TTL expired might accidentally call `release()` and unlock a mutual exclusion currently held by a different active worker.
3. **Inconsistent Polymorphic Target Scoping**: Locking a User (`App\Models\User:12`) vs an Order (`App\Models\Order:99`) vs a Billing Pipeline usually requires ad-hoc key concatenation across various backend services.
4. **Endpoint Middleware Gotchas**: Custom locking implementations can accidentally leave locks held indefinitely if a downstream controller crashes (`HTTP 500`) or throws early validation exceptions without executing a safe release cleanup inside a `finally` block.

Let's explore how our architecture solves each of these challenges cleanly.

---

## 2. The Driver-Based Manager Pattern (`Illuminate\Support\Manager`)

At the heart of the package is the `LockManager`, extending `Illuminate\Support\Manager` and implementing `LockManagerContract`.

```
                    +-----------------------+
                    |     Lock (Facade)     |
                    +-----------+-----------+
                                |
                                v
                   +------------------------+
                   |      LockManager       |
                   +----+--------------+----+
                        |              |
         +--------------+              +--------------+
         | driver('cache')                            | driver('database')
         v                                            v
+-----------------------+                    +-----------------------+
|    CacheLockDriver    |                    |  DatabaseLockDriver   |
+-----------------------+                    +-----------------------+
| ->acquire() / release |                    | ->acquire() / release |
| (Redis/Memcached/Arr) |                    | (SELECT FOR UPDATE)   |
+-----------------------+                    +-----------------------+
```

### Why a Manager?
By leveraging Laravel's `Manager` class, we decouple the API surface (`Lock::for()`) from the storage implementation (`CacheLockDriver` / `DatabaseLockDriver`).
- **Zero Overhead Resolution**: Drivers are lazily instantiated and cached (`$this->drivers[$name]`).
- **Runtime Swapping**: Developers can call `->using('database')` for critical transactional workloads and `->using('cache')` for high-throughput API webhooks within the exact same request lifecycle.
- **Strict Interface Contracts**: Every driver strictly adheres to `LockDriverContract`, ensuring input/output parity across storage mediums.

---

## 3. Polymorphic Target Key & Automatic Owner Resolution

How does `$user->lock('billing_charge')->acquire()` know how to construct a unique storage key while ensuring only the true owner can release it?

In `PendingLock::resolveStorageKey()` and owner determination logic, we inspect the target entity and application execution context:
```php
// Resolved Cache/DB Key:
"locks:billing_charge:App\Models\User:12"

// Automatically resolved owner token:
"user:12" // or job UUID / request hash
```
- When passed an **Eloquent Model**, `getMorphClass()` respects custom morph maps defined in `Relation::enforceMorphMap()`, ensuring database migrations and cache keys remain stable even if class namespaces change.
- When `acquire()` runs without an explicit owner, the builder inspects `Auth::id()`, the active queue job execution ID, or the HTTP request fingerprint to generate a deterministic, collision-free owner token. When `release()` is called later, the driver guarantees the token matches the stored owner before releasing the mutex.

---

## 4. Immutable Data Transfer Objects (`LockInfo`)

Instead of returning raw boolean states or untyped arrays that can be misread across layers, driver status checks return a strongly typed `LockInfo` DTO:

```php
final class LockInfo
{
    public function __construct(
        public readonly string $key,
        public readonly ?string $owner,
        public readonly ?CarbonImmutable $expiresAt,
        public readonly ?CarbonImmutable $createdAt,
    ) {}

    public function isExpired(): bool
    {
        if ($this->expiresAt === null) {
            return false;
        }

        return CarbonImmutable::now()->isAfter($this->expiresAt);
    }
}
```

### Why `CarbonImmutable` & Strict Ownership?
1. **Immutability**: `CarbonImmutable` guarantees that downstream controllers or event listeners cannot accidentally alter expiration timestamps when performing date checks (`$expiresAt->addSeconds(30)` returns a new instance, leaving the DTO intact).
2. **Deterministic Diagnostics**: By encapsulating `key`, `owner`, and `expiresAt`, our API allows developers and event listeners (`LockFailed`, `LockAcquired`) to log exact diagnostic details when concurrency collisions happen.

---

## 5. Smart Endpoint Middleware (`RequireLock`)

Our route middleware (`RequireLock`) introduces an important behavioral safeguard: **Automatic `finally` Release Cleanup**.

```php
public function handle(Request $request, Closure $next, string $action, string $ttl = '60', ?string $driver = null): Response
{
    $manager = app(LockManagerContract::class);
    $target = $request->user() ?? $request->ip();
    $pending = $manager->for($action, $target)->ttl((int) $ttl);

    // 1. Attempt to acquire the lock immediately
    if (! $pending->acquire()) {
        $pending->enforce('Action [' . $action . '] is currently locked.');
    }

    try {
        // 2. Execute downstream controller inside try...finally
        return $next($request);
    } finally {
        // 3. ALWAYS release lock in finally block whether request succeeded or failed
        $pending->release();
    }
}
```
If a user submits a request and the controller throws a validation error (`HTTP 422`) or encounters a database deadlock (`HTTP 500`), the `finally` block ensures the lock is immediately released. Users are never permanently blocked waiting for a lock's TTL to expire due to a temporary application error.

### Architectural Evolution: Atomic Block Execution (`block()`)
To provide identical safety directly inside controllers and queued jobs, `laravel-lock` exposes the fluent `$pending->block(Closure $callback, int $seconds = 60)` API:

1. **Check & Lock (`acquire()`)**: Atomically acquire the mutual exclusion lock across the storage driver (`SETNX` with expiration in Redis or row-level `SELECT ... FOR UPDATE` in SQL). If another worker holds the lock, `acquire` fails and throws a `LockAcquiredException` (`HTTP 429`).
2. **Execute (`$callback()`)**: Run the closure inside a `try...finally` block.
3. **Release (`release()`)**: Regardless of whether the closure returned successfully or threw an exception, the `finally` block guarantees `release()` is called, checking the owner token to safely release the mutex.

---

## 6. Eloquent `Prunable` Integration

When using database-backed distributed locks (`DatabaseLockDriver`), expired records whose TTL passed can accumulate in the `locks` database table over time. Rather than requiring custom cron jobs or complex cleanup queries, the `ZaberDev\Lock\Models\LockModel` model integrates directly with Laravel's native `Illuminate\Database\Eloquent\Prunable` trait:

```php
class LockModel extends Model
{
    use Prunable;

    public function prunable(): Builder
    {
        return static::query()->where('expires_at', '<=', CarbonImmutable::now());
    }
}
```
This allows developers to run `php artisan model:prune` or schedule it via `Schedule::command('model:prune', ['--model' => LockModel::class])->daily()` with zero custom code.

---

## 7. Agent-Aware Architecture (Laravel Boost Skills)

With the rise of AI-assisted engineering and [Laravel Boost](https://github.com/laravel/boost), modern Laravel packages are no longer consumed solely by human engineers—they are actively queried, integrated, and refactored by autonomous AI agents (Cursor, Claude Code, Copilot).

To ensure high-precision code generation and eliminate hallucinations, `laravel-lock` implements an **Agent-Aware Architecture**:
1. **Bundled Skill (`resources/boost/skills/laravel-lock/SKILL.md`)**: We ship a comprehensive, structured Markdown and YAML skill guide right inside the package repository. When an AI agent connects via the Boost MCP server (`php artisan boost:install`), Boost auto-discovers and indexes this skill.
2. **Auto-Synchronization Hook (`LockServiceProvider::autoPublishBoostSkill`)**: When our package boots in console (`php artisan ...`), our service provider checks if Laravel Boost or the `.ai/skills/` directory is present in the host application. If detected, it automatically synchronizes our skill folder directly into `base_path('.ai/skills/laravel-lock')` if it hasn't already been published.
3. **Explicit Composer Metadata (`composer.json` -> `extra.boost.skills`)**: We declare our skill paths inside `composer.json` so external AI tooling and discovery agents can instantly resolve and verify available domain skills without scanning arbitrary directories.

By packaging operational rules, architectural gotchas, and idiomatic API patterns (`->block()`, `HasLocks` trait, polymorphic key resolution) directly alongside source code, we ensure that both human developers and their AI assistants write robust, concurrency-safe locking patterns from day one.

---

## 8. Declarative Concurrency via PHP Attributes (`#[Lock]`)

Beyond the imperative `HasLocks::lock()` API, the package also supports a purely declarative style: attaching a `#[Lock]` attribute directly to a model class and letting the package wire up acquisition and release automatically. This is implemented entirely inside `HasLocks` (no new trait) via a `bootHasLocks()` static method:

```php
public static function bootHasLocks(): void
{
    foreach ((new ReflectionClass(static::class))->getAttributes(LockAttribute::class) as $attribute) {
        static::registerLockAttribute($attribute->newInstance());
    }
}
```

Laravel automatically invokes `boot{TraitName}()` for every trait used by a model the first time that model class boots — the same convention `Illuminate\Database\Eloquent\SoftDeletes::bootSoftDeletes()` relies on internally. This gives `HasLocks` a zero-configuration hook to inspect `ReflectionClass::getAttributes()` for `#[Lock]` metadata without any explicit call site in the consuming model.

### Why `registerModelEvent()` instead of dynamic `static::{$event}()` calls

Once a `#[Lock]` instance is read, its declared events (`updating`, `deleting`, etc.) need listeners registered. The natural-looking approach — `static::{$event}($callback)`, a dynamic static method call — is a trap: `restoring`, `restored`, `forceDeleting`, and `forceDeleted` are only exposed as *public static methods* by the `SoftDeletes` trait. Calling `static::restoring(...)` on a plain model without `SoftDeletes` fatals with "call to undefined method." Instead, `HasLocks` uses `static::registerModelEvent($event, $callback)` — the `protected static` primitive from `Illuminate\Database\Eloquent\Concerns\HasEvents` that every Eloquent model exposes unconditionally, and which `SoftDeletes` itself is built on top of. This lets `#[Lock(on: ['restoring'])]` register cleanly even on models without `SoftDeletes` — the listener is simply never invoked if that event never fires.

### The `Dispatcher::invokeListeners()` halting pitfall

This is the single most important correctness detail in the implementation. Eloquent fires its pre-events (`creating`, `saving`, `updating`, `deleting`) via `fireModelEvent($event)` with `$halt = true` by default, checking the result with `=== false`:

```php
if ($this->fireModelEvent('updating') === false) {
    return false;
}
```

Internally, `Illuminate\Events\Dispatcher::invokeListeners()` honors `$halt` by returning the **first non-null** listener response immediately — it does not continue calling the remaining listeners:

```php
if ($halt && ! is_null($response)) {
    return $response;
}
```

This means the acquire-listener registered by `#[Lock]` must return `null` on a successful acquisition, never `true`. Returning `true` would look like a legitimate "halt" response to the dispatcher and silently prevent every other `updating`/`deleting` listener on that model from ever running — including Observers, other packages' trait hooks, or the application's own `static::updating()` closures — the moment a developer adds `#[Lock]` to an existing model. Only a genuine `false` (the documented Eloquent convention for cancelling the operation, used when `throw: false`) or a thrown `LockAcquisitionException` (when `throw: true`, the default) are allowed to short-circuit.

### Owner-token continuity between paired events

`updating` and `updated` fire as two separate event dispatches, so the owner token generated when the lock is acquired must survive between them to release the *same* lock later. `HasLocks` stores it in a plain per-instance property, `protected array $lockAttributeOwners`, keyed by `"{event}:{action}"`. Because it's an ordinary instance property (not a static map keyed by `spl_object_id()`), it needs no manual cleanup — it is garbage collected naturally along with the model instance.

### Accepted limitation: TTL-bounded leaks on mid-persist exceptions

Because acquisition and release are tied to Eloquent's *paired* events rather than a `try...finally` wrapped around `save()`/`delete()`, an exception thrown between the "ing" and "ed" event (e.g. a database error mid-`UPDATE`) prevents the "ed" event — and therefore the release — from ever running. Overriding `save()`/`delete()` directly inside the trait was considered and rejected: a model that defines its own `save()`/`delete()` would silently shadow the trait's version, and the override would need to coordinate awkwardly with `SoftDeletes`'s own `delete()`/`restore()` overrides. The package accepts this as a documented, TTL-bounded limitation instead of engineering around it — the correct mitigation is choosing a sensibly short `ttl` for attribute-driven locks, not chasing every exception path.

---

## 9. Summary for Contributors & Students

By studying this codebase, you will see how modern Laravel 13 packages combine:
- **Service Providers** (`LockServiceProvider`) for dependency container registration, configuration publishing, and auto-discovering AI skills.
- **Contract-first engineering** (`LockDriverContract`, `LockManagerContract`) for mockable, highly testable code.
- **Fluent APIs** (`PendingLock`) to provide a delightful, readable developer experience (`Lock::for('billing', $user)->ttl(60)->acquire()`).
- **Orchestra Testbench 11** (`tests/TestCase.php`) for testing packages against real Laravel container pipelines in memory.

We invite you to explore the `src/` directory and see these patterns in action!
