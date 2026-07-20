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

## 8. Summary for Contributors & Students

By studying this codebase, you will see how modern Laravel 13 packages combine:
- **Service Providers** (`LockServiceProvider`) for dependency container registration, configuration publishing, and auto-discovering AI skills.
- **Contract-first engineering** (`LockDriverContract`, `LockManagerContract`) for mockable, highly testable code.
- **Fluent APIs** (`PendingLock`) to provide a delightful, readable developer experience (`Lock::for('billing', $user)->ttl(60)->acquire()`).
- **Orchestra Testbench 11** (`tests/TestCase.php`) for testing packages against real Laravel container pipelines in memory.

We invite you to explore the `src/` directory and see these patterns in action!
