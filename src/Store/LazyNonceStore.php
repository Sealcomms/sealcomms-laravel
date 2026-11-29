<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Store;

use Closure;
use Sealcomms\Store\NonceStore;
use Sealcomms\Store\NonceStoreException;
use Throwable;

/**
 * Defers connecting to the nonce store until it is used, so an unreachable Redis surfaces as
 * NonceStoreException (503 replay_store_unavailable) instead of a missing store (misconfigured).
 * phpredis connects when the client is created; Predis connects on the first command.
 */
final class LazyNonceStore implements NonceStore
{
    private ?NonceStore $store = null;

    /**
     * @param Closure(): NonceStore $factory
     */
    public function __construct(
        private readonly Closure $factory,
        private readonly string $identity,
        private readonly bool $shared = true,
    ) {
    }

    public function add(string $key, int $ttlSeconds): bool
    {
        return $this->store()->add($key, $ttlSeconds);
    }

    public function put(string $key, string $value, int $ttlSeconds): void
    {
        $this->store()->put($key, $value, $ttlSeconds);
    }

    public function take(string $key): ?string
    {
        return $this->store()->take($key);
    }

    public function increment(string $key, int $delta, int $ttlSeconds): int
    {
        return $this->store()->increment($key, $delta, $ttlSeconds);
    }

    public function isShared(): bool
    {
        return $this->shared;
    }

    public function identity(): string
    {
        return $this->identity;
    }

    public function evictionPolicy(): ?string
    {
        return $this->store()->evictionPolicy();
    }

    private function store(): NonceStore
    {
        if ($this->store === null) {
            try {
                $this->store = ($this->factory)();
            } catch (Throwable $e) {
                throw new NonceStoreException('sealcomms: nonce store unavailable', 0, $e);
            }
        }

        return $this->store;
    }
}
