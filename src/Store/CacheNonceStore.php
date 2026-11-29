<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Store;

use Illuminate\Contracts\Cache\Repository;
use Sealcomms\Store\NonceStore;
use Sealcomms\Store\NonceStoreException;
use Throwable;

/**
 * Nonce store on a Laravel cache store (SPEC 13.4, NOTES 2.3).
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

    public function isShared(): bool
    {
        return $this->shared;
    }
}
