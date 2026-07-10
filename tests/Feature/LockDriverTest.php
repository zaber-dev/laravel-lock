<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use ZaberDev\Lock\Events\LockAcquired;
use ZaberDev\Lock\Events\LockFailed;
use ZaberDev\Lock\Events\LockReleased;
use ZaberDev\Lock\Exceptions\LockAcquisitionException;
use ZaberDev\Lock\Facades\Lock;
use ZaberDev\Lock\Tests\TestCase;

class LockDriverTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function cache_driver_acquires_and_releases_lock(): void
    {
        $pending = Lock::for('cache_action')->using('cache')->ttl(10);

        $this->assertFalse($pending->isLocked());

        $acquired = $pending->acquire();
        $this->assertTrue($acquired);
        $this->assertTrue($pending->isLocked());
        $this->assertTrue($pending->isOwnedByCurrent());

        // A second independent lock builder with a different owner token should fail to acquire
        $otherPending = Lock::for('cache_action')->using('cache')->owner('other-owner-token');
        $this->assertFalse($otherPending->acquire());

        // And should fail to release since it doesn't own the lock
        $this->assertFalse($otherPending->release());
        $this->assertTrue($pending->isLocked());

        // The original owner can release successfully
        $released = $pending->release();
        $this->assertTrue($released);
        $this->assertFalse($pending->isLocked());
    }

    #[Test]
    public function database_driver_acquires_and_releases_lock(): void
    {
        $pending = Lock::for('db_action')->using('database')->ttl(10);

        $this->assertFalse($pending->isLocked());

        $acquired = $pending->acquire();
        $this->assertTrue($acquired);
        $this->assertTrue($pending->isLocked());
        $this->assertTrue($pending->isOwnedByCurrent());

        $otherPending = Lock::for('db_action')->using('database')->owner('different-owner');
        $this->assertFalse($otherPending->acquire());
        $this->assertFalse($otherPending->release());

        $released = $pending->release();
        $this->assertTrue($released);
        $this->assertFalse($pending->isLocked());
    }

    #[Test]
    public function force_release_unlocks_regardless_of_owner(): void
    {
        $pending = Lock::for('force_action')->using('cache')->owner('owner-A');
        $pending->acquire();

        $this->assertTrue($pending->isLocked());

        $other = Lock::for('force_action')->using('cache')->owner('owner-B');
        $this->assertFalse($other->release());
        $this->assertTrue($other->forceRelease());
        $this->assertFalse($pending->isLocked());
    }

    #[Test]
    public function refresh_extends_lock_expiration(): void
    {
        $pending = Lock::for('refresh_action')->using('cache')->ttl(5);
        $pending->acquire();

        $initialInfo = $pending->info();
        $this->assertNotNull($initialInfo);

        $refreshed = $pending->refresh(60);
        $this->assertTrue($refreshed);

        $updatedInfo = $pending->info();
        $this->assertNotNull($updatedInfo);
        $this->assertTrue($updatedInfo->expiresAt->isAfter($initialInfo->expiresAt));
    }

    #[Test]
    public function block_executes_callback_and_releases_lock_automatically(): void
    {
        $executed = false;

        $result = Lock::for('block_test')->using('cache')->block(function () use (&$executed) {
            $executed = true;
            return 'callback_result';
        }, 15);

        $this->assertTrue($executed);
        $this->assertSame('callback_result', $result);
        $this->assertFalse(Lock::for('block_test')->using('cache')->isLocked());
    }

    #[Test]
    public function block_releases_lock_when_callback_throws_exception(): void
    {
        try {
            Lock::for('block_error_test')->using('cache')->block(function () {
                throw new \RuntimeException('Simulated failure inside block');
            }, 15);
            $this->fail('Expected exception was not thrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated failure inside block', $e->getMessage());
        }

        $this->assertFalse(Lock::for('block_error_test')->using('cache')->isLocked());
    }

    #[Test]
    public function block_throws_lock_acquisition_exception_if_already_locked(): void
    {
        $holder = Lock::for('busy_action')->using('cache')->ttl(30);
        $holder->acquire();

        $this->expectException(LockAcquisitionException::class);

        Lock::for('busy_action')->using('cache')->block(function () {
            return 'should not run';
        }, 15, 1);
    }
}
