---
name: laravel-lock
description: Expert AI guidance, architectural best practices, and exact API patterns for implementing application-level distributed locks, mutual exclusion, and concurrency control using `zaber-dev/laravel-lock` (`Lock` facade, `HasLocks` trait, polymorphic targeting, drivers, atomic `block()`, exception enforcing, and route middleware).
---

# Laravel Lock (`zaber-dev/laravel-lock`) Skill Guide

`zaber-dev/laravel-lock` is a driver-based distributed locking package for Laravel (11, 12 & 13+) designed for persistent, entity-scoped mutual exclusion and concurrency control with interchangeable cache and database storage.

When working with or generating code using `laravel-lock`, strictly adhere to the patterns and architectural rules outlined below.

---

## 1. Core Architecture & Concepts

Unlike basic cache-level locks, `laravel-lock` provides:
1. **Polymorphic Entity Targeting & Automatic Owner Tracking**: Attach locks directly to Eloquent models (`$user->lock('billing_charge')->acquire()`) or scalar targets (`$orderId`). When passed an Eloquent model, it resolves to `action:App_Models_User:12` respecting `Relation::enforceMorphMap()`.
2. **Multi-Driver Storage (`Manager` pattern)**: Swappable storage mediums per request (`cache` vs `database`).
3. **Immutable DTOs (`LockInfo`)**: Exact CarbonImmutable time calculations and strict owner token diagnostics.
4. **Atomic In-Flight Execution (`block()`)**: Prevents race conditions and duplicate executions by acquiring exclusive locks before running callbacks and automatically releasing them in a `finally` block.
5. **Smart Route Middleware (`RequireLock`)**: Checks and acquires the lock before controller execution, ensuring automatic release upon completion or failure (`try...finally`) so validation/server errors don't leave locks stuck.

---

## 2. When to Use Which Driver

The package supports two primary drivers configured in `config/locks.php`:
- **`cache` (Default)**: Uses Laravel's cache stores (Redis, Memcached, Array). Ideal for high-throughput API endpoints, webhook deduplication, and short-lived mutual exclusion.
- **`database`**: Stores records in the `locks` table with `owner_token`, `target_type`, `target_id`, and `expires_at`. Ideal when locks must survive server restarts, audit trails are needed, or across microservices sharing a relational database without Redis (`SELECT ... FOR UPDATE`).

```php
// Use cache driver explicitly
Lock::for('webhook_process', $webhookId)->using('cache')->ttl(30)->acquire();

// Use database driver explicitly
Lock::for('monthly_payout', $user)->using('database')->ttl(3600)->acquire();
```

---

## 3. Eloquent Model Integration (`HasLocks` Trait)

Always attach the `HasLocks` trait to Eloquent models that require concurrency locking (e.g., `User`, `Order`, `Account`):

```php
namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use ZaberDev\Lock\HasLocks;

class User extends Authenticatable
{
    use HasLocks;
}
```

### Model Lock Methods
```php
// Acquire a lock targeting this user instance
if ($user->lock('billing_charge')->ttl(60)->acquire()) {
    try {
        // Process charge...
    } finally {
        $user->lock('billing_charge')->release();
    }
}

// Check status
if ($user->isLocked('billing_charge')) { // or $user->lock('billing_charge')->isLocked()
    $remaining = $user->lock('billing_charge')->remaining(); // seconds (int)
}

// Immediately and forcibly release a lock (regardless of owner token)
$user->forceReleaseLock('billing_charge');

// Enforce lock availability (throws LockAcquisitionException with HTTP 429 if held by another owner)
$user->lock('billing_charge')->enforce();
$user->lock('billing_charge')->enforce('Please wait while your previous transaction completes.');

// Access persistent database records via Eloquent relation (when using database driver)
$user->locks()->where('action', 'billing_charge')->get();
```

---

## 4. Declarative Locking via the `#[Lock]` Attribute

For models that should always be write-protected, prefer the `#[Lock]` attribute over manual `->lock()->acquire()`/`->release()` calls. It hooks into Eloquent's paired lifecycle events and handles acquisition/release automatically:

```php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use ZaberDev\Lock\Attributes\Lock;
use ZaberDev\Lock\HasLocks;

#[Lock] // Defaults: on: ['updating', 'deleting'], ttl: 60, throw: true
class Invoice extends Model
{
    use HasLocks; // Required — the attribute is only read by HasLocks::bootHasLocks()
}
```

### Attribute Signature
```php
#[Lock(
    action: 'update',   // Explicit action name; default is derived per-event ('update', 'delete', 'create', 'save', 'restore', 'forceDelete')
    on: ['updating'],    // Eloquent "ing" events to guard: 'updating'/'deleting' by default (PK already known)
    ttl: 30,             // Lock TTL in seconds (default 60)
    driver: 'database',  // Storage driver override (default: package's configured default)
    block: 5,            // Seconds to wait for the lock (default null = fail fast)
    throw: false,        // false = cancel the operation silently (save()/delete() return false) instead of throwing
)]
```

`#[Lock]` is repeatable — stack multiple attributes to give different event groups independent policies (different `action`/`ttl`/`driver`).

### Rules for AI Agents
- **`creating`/`saving` are opt-in only** and must never be recommended as a per-row guard: they fire before the model has a primary key, so the lock collapses to one shared key across every new instance of that class (deliberately serializes all creates, not just duplicates).
- Do not suggest overriding `save()`/`delete()` to "fix" lock release around exceptions — the package intentionally uses paired Eloquent events (`updating`→`updated`, etc.) and accepts a TTL-bounded leak if persistence throws mid-write. Recommend a modest `ttl` instead.
- `throw: true` (default) raises `LockAcquisitionException` (HTTP 423); `throw: false` mirrors Eloquent's own event-cancellation convention (`save()`/`update()`/`delete()` return `false`, no exception).

---

## 5. Facade & Direct Usage (`Lock::`)

For global actions or scalar targets (`$ip`, `$jobId`, `$id`), use the `Lock` facade:

```php
use ZaberDev\Lock\Facades\Lock;

// Initiate locks
Lock::for('global_sync')->ttl(300)->acquire(); // Or ->forSeconds(300) / ->forMinutes(5)
Lock::on('generate_invoice', $invoiceId)->ttl(120)->acquire(); // `on()` is an alias for `for()`

// Quick inspections on facade
if (Lock::isLocked('global_sync')) {
    // ...
}

// Forcibly release
Lock::forceRelease('generate_invoice', $invoiceId);
```

---

## 6. Atomic Execution & Safe Concurrency (`->block()`)

**Best Practice:** Whenever performing an action that must never run concurrently across threads or requests (e.g., financial charges, PDF generation, inventory updates), use `block()` instead of manual `acquire()` + `release()`:

```php
use ZaberDev\Lock\Facades\Lock;
use ZaberDev\Lock\Exceptions\LockAcquisitionException;

try {
    $result = Lock::for('process_order', $order)->block(
        callback: function () use ($orderService, $order) {
            return $orderService->fulfill($order);
        },
        ttlSeconds: 60,     // Total lock expiration timeout
        blockSeconds: 5     // Optional max time to wait for acquiring the lock
    );
} catch (LockAcquisitionException $e) {
    return response()->json([
        'error' => $e->getMessage(),
        'lock_info' => [
            'key' => $e->getLockInfo()?->key,
            'expires_at' => $e->getLockInfo()?->expiresAt,
        ],
    ], 429);
}
```

---

## 7. Route & Endpoint Middleware (`lock`)

The package automatically registers the `lock` route middleware alias:

```php
use Illuminate\Support\Facades\Route;

// Syntax: lock:{action},{ttl_in_seconds},{optional_driver}
Route::post('/checkout', [CheckoutController::class, 'store'])
    ->middleware('lock:checkout_process,60');

Route::post('/export-data', [ExportController::class, 'generate'])
    ->middleware('lock:export_data,300,database');
```

**Key Behavior:**
- Automatically targets `$request->user() ?? $request->ip()`.
- Throws HTTP 429 (`LockAcquisitionException`) before controller execution if the lock cannot be acquired immediately.
- Automatically releases the lock inside a `try...finally` block after the controller finishes executing, even if the controller throws an exception or returns a validation error (`HTTP 422`).

---

## 8. Exception Handling & HTTP 429 Responses

`ZaberDev\Lock\Exceptions\LockAcquisitionException` extends `Symfony\Component\HttpKernel\Exception\HttpException` (`HTTP 429`).
When thrown in web or API controllers, Laravel automatically renders a `429 Too Many Requests` response.

```php
use ZaberDev\Lock\Exceptions\LockAcquisitionException;

// Catching explicitly in service/action layers:
try {
    $account->lock('payout_transfer')->enforce();
} catch (LockAcquisitionException $e) {
    // $e->getLockInfo()   -> returns LockInfo DTO
    // $e->getStatusCode() -> 429
}
```

---

## 9. Database Migration & Pruning

When using the `database` driver, ensure the migration is published and run:
```bash
php artisan vendor:publish --tag=locks-migrations
php artisan migrate
```

To automatically clean up expired database records, schedule the pruning command in `routes/console.php` (Laravel 11+) or `app/Console/Kernel.php`:

```php
use Illuminate\Support\Facades\Schedule;
use ZaberDev\Lock\Models\LockModel;

Schedule::command('model:prune', ['--model' => LockModel::class])->daily();
```

---

## Summary Checklist for AI Agents

1. Always use `use ZaberDev\Lock\Facades\Lock;` when referencing the facade.
2. Ensure models use `use ZaberDev\Lock\HasLocks;` before calling `$model->lock()`.
3. Prefer `$pending->block(fn() => ...)` for state-mutating actions to ensure safe `try...finally` release handling and exception propagation.
4. Use `->ttl(seconds)` or `->forMinutes(minutes)` to configure appropriate lock timeouts.
5. Rely on the `lock` middleware for simple HTTP endpoints where user or IP locking is sufficient.
6. Prefer `#[Lock(...)]` over manual `->lock()->acquire()`/`->release()` calls when the desired semantics is "serialize writes to this row" — it needs no boilerplate in controllers/services and can't be forgotten.
