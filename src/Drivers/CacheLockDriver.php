<?php

declare(strict_types=1);

namespace ZaberDev\Lock\Drivers;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use ZaberDev\Lock\Contracts\LockDriverContract;
use ZaberDev\Lock\DTO\LockInfo;

/**
 * Storage driver implementing distributed locking via Laravel's Cache repositories (Redis, Memcached, Array, etc.).
 */
class CacheLockDriver implements LockDriverContract
{
    public function __construct(
        protected CacheRepository $cache,
        protected string $prefix = 'lock:'
    ) {}

    /**
     * {@inheritDoc}
     */
    public function get(string $key): ?LockInfo
    {
        $payload = $this->cache->get($this->formatKey($key));

        if (! is_array($payload) || ! isset($payload['owner'], $payload['expires_at'], $payload['created_at'])) {
            return null;
        }

        $expiresAt = CarbonImmutable::createFromTimestamp($payload['expires_at']);

        if (CarbonImmutable::now()->isAfter($expiresAt)) {
            $this->forceRelease($key);

            return null;
        }

        return new LockInfo(
            key: $key,
            owner: (string) $payload['owner'],
            expiresAt: $expiresAt,
            createdAt: CarbonImmutable::createFromTimestamp($payload['created_at']),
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

        $formattedKey = $this->formatKey($key);
        $now = CarbonImmutable::now();
        $expiresAt = $now->addSeconds($seconds);

        $payload = [
            'owner' => $owner,
            'expires_at' => $expiresAt->getTimestamp(),
            'created_at' => $now->getTimestamp(),
        ];

        $acquired = $this->cache->add($formattedKey, $payload, $seconds);

        if ($acquired || $blockSeconds === null || $blockSeconds <= 0) {
            return $acquired;
        }

        $starting = microtime(true);

        while (! $acquired && (microtime(true) - $starting) < $blockSeconds) {
            usleep(250000); // 250 milliseconds

            $now = CarbonImmutable::now();
            $payload['expires_at'] = $now->addSeconds($seconds)->getTimestamp();
            $payload['created_at'] = $now->getTimestamp();

            $acquired = $this->cache->add($formattedKey, $payload, $seconds);
        }

        return $acquired;
    }

    /**
     * {@inheritDoc}
     */
    public function release(string $key, ?string $owner = null): bool
    {
        if ($owner === null) {
            return $this->forceRelease($key);
        }

        $info = $this->get($key);

        if ($info === null || ! $info->isOwnedBy($owner)) {
            return false;
        }

        return $this->forceRelease($key);
    }

    /**
     * {@inheritDoc}
     */
    public function refresh(string $key, string $owner, int $seconds): bool
    {
        $info = $this->get($key);

        if ($info === null || ! $info->isOwnedBy($owner)) {
            return false;
        }

        $now = CarbonImmutable::now();
        $expiresAt = $now->addSeconds($seconds);

        $payload = [
            'owner' => $owner,
            'expires_at' => $expiresAt->getTimestamp(),
            'created_at' => $info->createdAt->getTimestamp(),
        ];

        return $this->cache->put($this->formatKey($key), $payload, $seconds);
    }

    /**
     * {@inheritDoc}
     */
    public function forceRelease(string $key): bool
    {
        return $this->cache->forget($this->formatKey($key));
    }

    /**
     * {@inheritDoc}
     */
    public function flush(?string $prefix = null): int
    {
        $this->cache->clear();

        return 0;
    }

    /**
     * Format the storage key with prefix.
     */
    protected function formatKey(string $key): string
    {
        return $this->prefix . $key;
    }
}
