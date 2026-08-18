<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use ZaberDev\Lock\Attributes\Lock;
use ZaberDev\Lock\Exceptions\InvalidLockEventException;
use ZaberDev\Lock\Exceptions\LockAcquisitionException;
use ZaberDev\Lock\HasLocks;
use ZaberDev\Lock\Tests\TestCase;

#[Lock]
class DefaultLockPost extends Model
{
    use HasLocks;

    protected $table = 'lock_attribute_posts';
    protected $guarded = [];
}

#[Lock(action: 'update', on: ['updating'], throw: false)]
class SilentLockPost extends Model
{
    use HasLocks;

    protected $table = 'lock_attribute_posts';
    protected $guarded = [];
}

#[Lock(action: 'update', on: ['updating'], ttl: 5, driver: 'database')]
class DatabaseDrivenLockPost extends Model
{
    use HasLocks;

    protected $table = 'lock_attribute_posts';
    protected $guarded = [];
}

#[Lock(action: 'create', on: ['creating'])]
class CreatingLockPost extends Model
{
    use HasLocks;

    protected $table = 'lock_attribute_posts';
    protected $guarded = [];
}

#[Lock(on: ['bogusEvent'])]
class InvalidEventLockPost extends Model
{
    use HasLocks;

    protected $table = 'lock_attribute_posts';
    protected $guarded = [];
}

#[Lock(action: 'update', on: ['updating'], ttl: 30, driver: 'cache')]
#[Lock(action: 'delete', on: ['deleting'], ttl: 300, driver: 'database')]
class StackedLockPost extends Model
{
    use HasLocks;

    protected $table = 'lock_attribute_posts';
    protected $guarded = [];
}

class LockAttributeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('lock_attribute_posts', function ($table) {
            $table->id();
            $table->string('title');
            $table->timestamps();
        });
    }

    #[Test]
    public function default_config_holds_lock_during_updating_and_releases_after_updated(): void
    {
        $post = DefaultLockPost::create(['title' => 'Original']);

        $heldDuringUpdate = null;
        DefaultLockPost::updating(function (DefaultLockPost $model) use (&$heldDuringUpdate) {
            $heldDuringUpdate = $model->isLocked('update');
        });

        $post->update(['title' => 'Updated']);

        $this->assertTrue($heldDuringUpdate);
        $this->assertFalse($post->isLocked('update'));
    }

    #[Test]
    public function default_config_holds_lock_during_deleting_and_releases_after_deleted(): void
    {
        $post = DefaultLockPost::create(['title' => 'To Delete']);

        $heldDuringDelete = null;
        DefaultLockPost::deleting(function (DefaultLockPost $model) use (&$heldDuringDelete) {
            $heldDuringDelete = $model->isLocked('delete');
        });

        $post->delete();

        $this->assertTrue($heldDuringDelete);
        $this->assertFalse($post->isLocked('delete'));
    }

    #[Test]
    public function concurrent_update_throws_by_default_when_lock_already_held(): void
    {
        $post = DefaultLockPost::create(['title' => 'Original']);
        $post->lock('update')->acquire();

        $this->expectException(LockAcquisitionException::class);

        try {
            $post->update(['title' => 'Should Not Persist']);
        } finally {
            $this->assertSame('Original', $post->fresh()->title);
        }
    }

    #[Test]
    public function throw_false_cancels_save_silently(): void
    {
        $post = SilentLockPost::create(['title' => 'Original']);
        $post->lock('update')->acquire();

        $post->title = 'Should Not Persist';
        $result = $post->save();

        $this->assertFalse($result);
        $this->assertSame('Original', $post->fresh()->title);
    }

    #[Test]
    public function custom_ttl_and_driver_are_respected_while_lock_is_held(): void
    {
        $post = DatabaseDrivenLockPost::create(['title' => 'Original']);

        $remaining = null;
        DatabaseDrivenLockPost::updating(function (DatabaseDrivenLockPost $model) use (&$remaining) {
            $remaining = $model->lock('update')->using('database')->remaining();
        });

        $post->update(['title' => 'Updated']);

        $this->assertNotNull($remaining);
        $this->assertGreaterThan(0, $remaining);
        $this->assertLessThanOrEqual(5, $remaining);
    }

    #[Test]
    public function default_action_names_are_verbs_not_raw_event_names(): void
    {
        $post = DefaultLockPost::create(['title' => 'Original']);

        $lockedByVerb = null;
        $lockedByRawEvent = null;
        DefaultLockPost::updating(function (DefaultLockPost $model) use (&$lockedByVerb, &$lockedByRawEvent) {
            $lockedByVerb = $model->isLocked('update');
            $lockedByRawEvent = $model->isLocked('updating');
        });

        $post->update(['title' => 'Updated']);

        $this->assertTrue($lockedByVerb);
        $this->assertFalse($lockedByRawEvent);
    }

    #[Test]
    public function creating_is_opt_in_and_scoped_class_wide_since_no_id_exists_yet(): void
    {
        $existing = CreatingLockPost::create(['title' => 'Existing']);
        $existing->lock('create')->acquire();

        $this->expectException(LockAcquisitionException::class);

        CreatingLockPost::create(['title' => 'New Row']);
    }

    #[Test]
    public function invalid_lifecycle_event_throws_on_boot(): void
    {
        $this->expectException(InvalidLockEventException::class);

        InvalidEventLockPost::create(['title' => 'Irrelevant']);
    }

    #[Test]
    public function repeatable_attributes_apply_independent_policies_per_event(): void
    {
        $post = StackedLockPost::create(['title' => 'Original']);

        $updateRemaining = null;
        StackedLockPost::updating(function (StackedLockPost $model) use (&$updateRemaining) {
            $updateRemaining = $model->lock('update')->using('cache')->remaining();
        });

        $post->update(['title' => 'Updated']);

        $this->assertNotNull($updateRemaining);
        $this->assertLessThanOrEqual(30, $updateRemaining);

        $deleteRemaining = null;
        StackedLockPost::deleting(function (StackedLockPost $model) use (&$deleteRemaining) {
            $deleteRemaining = $model->lock('delete')->using('database')->remaining();
        });

        $post->delete();

        $this->assertNotNull($deleteRemaining);
        $this->assertLessThanOrEqual(300, $deleteRemaining);
    }
}
