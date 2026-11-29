<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Session;

use Illuminate\Http\Request;
use Psr\Http\Message\ServerRequestInterface;
use Sealcomms\Laravel\Contracts\SessionBinding as LaravelSessionBinding;
use Sealcomms\Laravel\Http\RequestBridge;
use Sealcomms\Session\ResolvedSession;
use Sealcomms\Session\SessionBinding;

/**
 * Core SessionBinding resolving through the Illuminate request carried by the PSR-7 request.
 */
final class CoreSessionBinding implements SessionBinding
{
    public function __construct(private readonly LaravelSessionBinding $binding)
    {
    }

    public function resolve(ServerRequestInterface $request): ?ResolvedSession
    {
        $laravel = $request->getAttribute(RequestBridge::LARAVEL_REQUEST);

        return $laravel instanceof Request ? $this->binding->resolve($laravel) : null;
    }

    public function attach(string $sessionId, #[\SensitiveParameter] string $binding, ?string $bffClient): void
    {
        $this->binding->attach($sessionId, $binding, $bffClient);
    }

    public function confirm(ServerRequestInterface $request, string $sessionId): bool
    {
        $laravel = $request->getAttribute(RequestBridge::LARAVEL_REQUEST);

        return $laravel instanceof Request && $this->binding->confirm($laravel, $sessionId);
    }

    public function detach(string $sessionId): void
    {
        $this->binding->detach($sessionId);
    }
}
