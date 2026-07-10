<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Eloquent model representing an active distributed lock in the database.
 *
 * @property int $id
 * @property string $key
 * @property string $owner
 * @property string|null $target_type
 * @property string|int|null $target_id
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class LockModel extends Model
{
    use Prunable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'key',
        'owner',
        'target_type',
        'target_id',
        'expires_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
        ];
    }

    /**
     * Get the table associated with the model.
     */
    public function getTable(): string
    {
        return config('locks.drivers.database.table', parent::getTable());
    }

    /**
     * Get the polymorphic target entity associated with the lock.
     */
    public function target(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Get the prunable model query to purge expired locks from the database.
     */
    public function prunable(): Builder
    {
        return static::query()->where('expires_at', '<=', CarbonImmutable::now());
    }
}
