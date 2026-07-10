<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Drivers;

use Carbon\CarbonImmutable;
use ZaberDev\Lock\Contracts\LockDriverContract;
use ZaberDev\Lock\DTO\LockInfo;
use ZaberDev\Lock\Models\LockModel;

/**
 * Storage driver implementing distributed locking using an Eloquent database table with atomic transactional locks.
 */
class DatabaseLockDriver implements LockDriverContract
{
    /**
     * {@inheritDoc}
     */
    public function get(string $key): ?LockInfo
    {
        $lock = LockModel::query()->where('key', $key)->first();

        if (! $lock) {
            return null;
        }

        $expiresAt = CarbonImmutable::instance($lock->expires_at);

        if (CarbonImmutable::now()->isAfter($expiresAt)) {
            $lock->delete();

            return null;
        }

        return new LockInfo(
            key: $lock->key,
            owner: (string) $lock->owner,
            expiresAt: $expiresAt,
            createdAt: CarbonImmutable::instance($lock->created_at ?: CarbonImmutable::now()),
            targetType: $lock->target_type,
            targetId: $lock->target_id,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function acquire(string $key, string $owner, int $seconds = 60, ?int $blockSeconds = null, ?string $action = null, ?string $targetType = null, string|int|null $targetId = null): bool
    {
        if ($seconds <= 0) {
            $this->forceRelease($key);

            return false;
        }

        $starting = microtime(true);

        do {
            $now = CarbonImmutable::now();
            $expiresAt = $now->addSeconds($seconds);

            $acquired = LockModel::query()->getConnection()->transaction(function () use ($key, $owner, $expiresAt, $now, $targetType, $targetId) {
                $existing = LockModel::query()->where('key', $key)->lockForUpdate()->first();

                if ($existing) {
                    if ($now->isAfter(CarbonImmutable::instance($existing->expires_at))) {
                        $existing->delete();
                    } else {
                        return false;
                    }
                }

                if ($targetType === null && $targetId === null) {
                    [$_, $targetType, $targetId] = $this->parseKeyMetadata($key);
                }

                try {
                    LockModel::query()->insert([
                        'key' => $key,
                        'owner' => $owner,
                        'target_type' => $targetType,
                        'target_id' => $targetId,
                        'expires_at' => $expiresAt,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    return true;
                } catch (\Throwable $e) {
                    return false;
                }
            });

            if ($acquired || $blockSeconds === null || $blockSeconds <= 0) {
                return $acquired;
            }

            if ((microtime(true) - $starting) < $blockSeconds) {
                usleep(250000); // 250 milliseconds
            } else {
                break;
            }
        } while (true);

        return false;
    }

    /**
     * {@inheritDoc}
     */
    public function release(string $key, ?string $owner = null): bool
    {
        $query = LockModel::query()->where('key', $key);

        if ($owner !== null) {
            $query->where('owner', $owner);
        }

        return $query->delete() > 0;
    }

    /**
     * {@inheritDoc}
     */
    public function refresh(string $key, string $owner, int $seconds): bool
    {
        $lock = LockModel::query()->where('key', $key)->where('owner', $owner)->first();

        if (! $lock) {
            return false;
        }

        if (CarbonImmutable::now()->isAfter(CarbonImmutable::instance($lock->expires_at))) {
            $lock->delete();

            return false;
        }

        $lock->expires_at = CarbonImmutable::now()->addSeconds($seconds);

        return $lock->save();
    }

    /**
     * {@inheritDoc}
     */
    public function forceRelease(string $key): bool
    {
        return LockModel::query()->where('key', $key)->delete() > 0;
    }

    /**
     * {@inheritDoc}
     */
    public function flush(?string $prefix = null): int
    {
        $query = LockModel::query();

        if ($prefix !== null && $prefix !== '') {
            $query->where('key', 'like', $prefix . '%');
        }

        return $query->delete();
    }

    /**
     * Parse action, target type, and target ID from a formatted key string when storing in database.
     *
     * @return array{0: string, 1: string|null, 2: string|int|null}
     */
    protected function parseKeyMetadata(string $key): array
    {
        $parts = explode(':', $key);
        $action = $parts[0] ?? $key;
        $targetType = null;
        $targetId = null;

        if (count($parts) >= 3) {
            $targetType = $parts[1];
            $targetId = $parts[2];
        } elseif (count($parts) === 2) {
            $targetId = $parts[1];
        }

        return [$action, $targetType, $targetId];
    }
}
