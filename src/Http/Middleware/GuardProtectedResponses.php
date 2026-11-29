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
 * - a path under the API mount point over the limits of SPEC 4.6 is answered by the core with
 *   414 route_too_long before Laravel routing reaches exclusions or turns it into a 404 (R3: the
 *   guard is scoped to the mount point; other paths, e.g. web pages, are left to the application);
 * - on a protected path, an error answered outside the sealcomms middleware (no matching route,
 *   maintenance mode, post_max_size, a global middleware) is put through the sealcomms pipeline
 *   with a bare status body: a valid sealed request gets it sealed, anything else gets the
 *   mechanism error (missing_key, missing_proof, ...), so clients can always classify the answer
 *   (F3) and debug pages, exception messages and file paths (APP_DEBUG) never leave in clear.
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
        $raw = PathNormalizer::normalize(SealcommsMiddleware::rawPath($request));
        if ($this->underMount($raw) && !RoutePattern::withinLimits($raw, true)) {
            return app(SealcommsMiddleware::class)->handle($request, $next);
        }
        $response = $next($request);
        if (!$this->isUnsealedError($request, $response)) {
            return $response;
        }
        $bare = self::bare($response);
        if ($request->attributes->has(\Sealcomms\Http\Attributes::OPENED)) {
            // The sealcomms middleware already consumed this request's nonce: never open it twice.
            return $bare;
        }

        return app(SealcommsMiddleware::class)->sealAnswer($request, $bare);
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
        if ($path !== null && in_array($path, $config->endpoints, true)) {
            return false;
        }
        $route = $request->route();
        $name = is_object($route) ? $route->getName() : null;
        if ($path !== null && $config->excludedRoutes->matches($path, $name)) {
            return false;
        }
        // Routed requests: only routes behind the sealcomms middleware are protected.
        if (is_object($route)) {
            return app(SealedRoutes::class)->isSealed($route);
        }

        // Unrouted requests (404, maintenance mode): protected when they are under the mount path.
        return $this->underMount($raw);
    }

    private function underMount(string $raw): bool
    {
        $mount = $this->server->config->mountPath;

        return $mount === '' || $raw === $mount || str_starts_with($raw, $mount . '/');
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
