<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Sealcomms\Laravel\Http\SealedRoutes;
use Sealcomms\Protocol;
use Sealcomms\Route\PathNormalizer;
use Sealcomms\Route\RoutePattern;
use Sealcomms\Server\SealcommsServer;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global middleware, prepended to the HTTP kernel:
 *
 * - a path over the limits of SPEC 4.6 is answered by the core with 414 route_too_long before
 *   Laravel routing could turn it into a 404;
 * - on a protected path, an error answered outside the sealcomms middleware (maintenance mode,
 *   post_max_size, a global or earlier group middleware) never goes out with its body: it is
 *   replaced by a bare status message, so debug pages, exception messages and file paths
 *   (APP_DEBUG) cannot leak in clear.
 */
final class GuardProtectedResponses
{
    public function __construct(private readonly SealcommsServer $server)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->server->enabled()) {
            return $next($request);
        }
        if (!RoutePattern::withinLimits(PathNormalizer::normalize(SealcommsMiddleware::rawPath($request)), true)) {
            return app(SealcommsMiddleware::class)->handle($request, $next);
        }
        $response = $next($request);

        return $this->isUnsealedError($request, $response) ? self::bare($response) : $response;
    }

    private function isUnsealedError(Request $request, Response $response): bool
    {
        if ($response->getStatusCode() < 400
            || $response->headers->has(Protocol::HEADER_ERROR)
            || $response->headers->has(Protocol::HEADER_ENVELOPE)) {
            return false;
        }
        $config = $this->server->config;
        $raw = PathNormalizer::normalize(SealcommsMiddleware::rawPath($request));
        $path = SealcommsMiddleware::appPath($raw, $config->mountPath);
        if (in_array($path, $config->endpoints, true)) {
            return false;
        }
        $route = $request->route();
        $name = is_object($route) ? $route->getName() : null;
        if ($config->excludedRoutes->matches($path, $name)) {
            return false;
        }
        // Routed requests: only routes behind the sealcomms middleware are protected.
        if (is_object($route)) {
            return app(SealedRoutes::class)->isSealed($route);
        }

        // Unrouted requests (404, maintenance mode): protected when they are under the mount path.
        return $config->mountPath === '' || $raw === $config->mountPath || str_starts_with($raw, $config->mountPath . '/');
    }

    private static function bare(Response $response): Response
    {
        $status = $response->getStatusCode();
        $out = new JsonResponse(['message' => Response::$statusTexts[$status] ?? 'Error'], $status, ['cache-control' => 'no-store']);
        foreach (['retry-after', 'x-ratelimit-limit', 'x-ratelimit-remaining', 'allow', 'www-authenticate'] as $header) {
            if ($response->headers->has($header)) {
                $out->headers->set($header, $response->headers->get($header));
            }
        }

        return $out;
    }
}
