<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Http;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Routing\SortedMiddleware;
use Sealcomms\Laravel\Http\Middleware\ConfirmSealcommsSession;
use Sealcomms\Laravel\Http\Middleware\SealcommsMiddleware;

/**
 * Inspects the resolved middleware stack of routes: which routes are sealed, and whether they run
 * the confirm step after authentication (SPEC 1.4, N4).
 */
final class SealedRoutes
{
    /** @var array<string, bool> */
    private array $cache = [];

    public function __construct(private readonly Router $router)
    {
    }

    public function hasConfirmStep(?Route $route): bool
    {
        if ($route === null) {
            return false;
        }
        $key = spl_object_hash($route);

        return $this->cache[$key] ??= in_array(ConfirmSealcommsSession::class, $this->middleware($route), true);
    }

    public function isSealed(Route $route): bool
    {
        return in_array(SealcommsMiddleware::class, $this->middleware($route), true);
    }

    /**
     * @return list<string> resolved middleware class names, sorted by priority as Laravel runs them
     */
    public function middleware(Route $route): array
    {
        $sorted = (new SortedMiddleware($this->router->middlewarePriority, $this->router->gatherRouteMiddleware($route)))->all();

        return array_values(array_map(
            static fn ($m): string => is_string($m) ? explode(':', $m, 2)[0] : (is_object($m) ? $m::class : ''),
            $sorted,
        ));
    }
}
