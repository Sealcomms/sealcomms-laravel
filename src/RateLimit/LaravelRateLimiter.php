<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\RateLimit;

use Illuminate\Cache\RateLimiter as IlluminateRateLimiter;
use Sealcomms\RateLimit\RateLimiter;
use Sealcomms\Store\NonceStoreException;
use Throwable;

/**
 * Core rate-limit hook on Laravel's RateLimiter (handshakes per IP, incident reports).
 * A failing cache surfaces as NonceStoreException, which the core answers with 503.
 */
final class LaravelRateLimiter implements RateLimiter
{
    public function __construct(private readonly IlluminateRateLimiter $limiter)
    {
    }

    public function attempt(string $key, int $maxAttempts, int $windowSeconds): bool
    {
        try {
            return $this->limiter->hit('sealcomms:' . hash('sha256', $key), max(1, $windowSeconds)) <= $maxAttempts;
        } catch (Throwable $e) {
            throw new NonceStoreException('sealcomms: rate limiter store unavailable', 0, $e);
        }
    }
}
