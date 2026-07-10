<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use ZaberDev\Lock\HasLocks;
use ZaberDev\Lock\Tests\TestCase;

class TestUser extends Model
{
    use HasLocks;

    protected $table = 'test_users';
    protected $guarded = [];
}

class HasLocksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('test_users', function ($table) {
            $table->id();
            $table->string('email');
            $table->timestamps();
        });
    }

    #[Test]
    public function model_can_acquire_check_and_release_locks_via_trait(): void
    {
        $user = TestUser::create(['email' => 'test@example.com']);

        $this->assertFalse($user->isLocked('billing', 'database'));

        $acquired = $user->lock('billing')->using('database')->ttl(30)->acquire();
        $this->assertTrue($acquired);
        $this->assertTrue($user->isLocked('billing', 'database'));

        // Query active locks relation via database driver
        $this->assertCount(1, $user->locks);
        $this->assertSame('billing:ZaberDev_Lock_Tests_Feature_TestUser:1', $user->locks->first()->key);

        $released = $user->forceReleaseLock('billing', 'database');
        $this->assertTrue($released);
        $this->assertFalse($user->isLocked('billing', 'database'));
        $this->assertCount(0, $user->refresh()->locks);
    }
}
