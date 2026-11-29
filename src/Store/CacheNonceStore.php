<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Store;

use Illuminate\Contracts\Cache\Repository;
use Sealcomms\Store\NonceStore;
use Sealcomms\Store\NonceStoreException;
use Throwable;

/**
 * Nonce store on a Laravel cache store (SPEC 13.4, NOTES 2.3), for development and for
 * deployments without Redis. The default production store is RedisNonceStore on the
 * dedicated "sealcomms" Redis connection.
 *
 * add() relies on the store's atomic add (Redis SET NX through a script, database insert,
 * memcached add). take() is an atomic claim: the value is read, then only the caller that
 * wins an add() of a claim marker gets it. Every failure surfaces as NonceStoreException.
 */
final class CacheNonceStore implements NonceStore
{
    private const CLAIM_SUFFIX = ':taken';

    public function __construct(
        private readonly Repository $cache,
        private readonly bool $shared,
        private readonly string $identity,
        private readonly ?string $evictionPolicy = null,
        private readonly int $claimTtl = 600,
    ) {
    }

    public function add(string $key, int $ttlSeconds): bool
    {
        try {
            return (bool) $this->cache->add($key, 1, max(1, $ttlSeconds));
        } catch (Throwable $e) {
            throw new NonceStoreException('sealcomms: nonce store unavailable', 0, $e);
        }
    }

    public function put(string $key, string $value, int $ttlSeconds): void
    {
        try {
            if ($this->cache->put($key, $value, max(1, $ttlSeconds)) === false) {
                throw new NonceStoreException('sealcomms: nonce store write failed');
            }
        } catch (NonceStoreException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new NonceStoreException('sealcomms: nonce store unavailable', 0, $e);
        }
    }

    public function take(string $key): ?string
    {
        try {
            $value = $this->cache->get($key);
            if (!is_string($value)) {
                return null;
            }
            if (!$this->cache->add($key . self::CLAIM_SUFFIX, 1, $this->claimTtl)) {
                return null;
            }
            $this->cache->forget($key);

            return $value;
        } catch (Throwable $e) {
            throw new NonceStoreException('sealcomms: nonce store unavailable', 0, $e);
        }
    }

    public function increment(string $key, int $delta, int $ttlSeconds): int
    {
        try {
            $this->cache->add($key, 0, max(1, $ttlSeconds));
            $value = $this->cache->increment($key, $delta);
        } catch (Throwable $e) {
            throw new NonceStoreException('sealcomms: nonce store unavailable', 0, $e);
        }
        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
            throw new NonceStoreException('sealcomms: nonce store increment failed');
        }

        return (int) $value;
    }

    public function identity(): string
    {
        return $this->identity;
    }

    /**
     * Given by the adapter from the cache driver (database rows are never evicted, memcached evicts).
     */
    public function evictionPolicy(): ?string
    {
        return $this->evictionPolicy;
    }

    public function isShared(): bool
    {
        return $this->shared;
    }
}
