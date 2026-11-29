<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Sealcomms\Http\SealcommsMiddleware as CoreMiddleware;
use Sealcomms\Laravel\Http\InputNormalizer;
use Sealcomms\Laravel\Http\LaravelHandler;
use Sealcomms\Laravel\Http\RequestBridge;
use Sealcomms\Laravel\Http\SealedRoutes;
use Sealcomms\Laravel\Support\TempDirectory;
use Sealcomms\Route\PathNormalizer;
use Sealcomms\Route\RoutePattern;
use Sealcomms\Server\SealcommsServer;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laravel middleware (alias "sealcomms") running the core pipeline of SPEC 7.1:
 * endpoints, carrier selection, opening, route, BFF allowlist and replay checks, decrypted
 * input with Laravel's input normalization, and sealed responses. It runs after routing and
 * before the action, so HEAD on a protected route (which Laravel routes to GET actions) is
 * refused with 405 unsupported_method before the action runs.
 */
final class SealcommsMiddleware
{
    public function __construct(
        private readonly SealcommsServer $server,
        private readonly CoreMiddleware $core,
        private readonly RequestBridge $bridge,
        private readonly InputNormalizer $normalizer,
        private readonly TempDirectory $temp,
        private readonly SealedRoutes $routes,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        return $this->run($request, $next, false);
    }

    /**
     * Puts an answer produced outside this middleware (no host action runs) through the pipeline:
     * sealed for a valid sealed request, a mechanism error otherwise.
     */
    public function sealAnswer(Request $request, Response $answer): Response
    {
        return $this->run($request, static fn (): Response => $answer, true);
    }

    private function run(Request $request, Closure $next, bool $noAction): Response
    {
        if ($this->passesThrough($request)) {
            return $next($request);
        }

        $this->temp->ensure();
        $handler = new LaravelHandler(
            $request,
            $next,
            $this->bridge,
            $this->normalizer,
            $this->server->config->passwordFields,
            $this->temp,
            $noAction || $this->routes->hasConfirmStep($request->route()),
        );
        $result = $this->core->process($this->bridge->toPsrRequest($request), $handler);

        return $handler->passedThrough($result) ?? $this->bridge->toLaravelResponse($result);
    }

    /**
     * Fast path for disabled and excluded routes (no PSR-7 conversion); endpoints always go to the core.
     */
    private function passesThrough(Request $request): bool
    {
        $config = $this->server->config;
        $path = self::appPath(self::rawPath($request), $config->mountPath);
        if ($path === null || in_array($path, $config->endpoints, true)) {
            return false;
        }
        $name = $request->route()?->getName();
        // Over-long paths and names go to the core, which refuses them before any exclusion matching.
        if (!RoutePattern::withinLimits(PathNormalizer::normalize(self::rawPath($request)), true) || ($name !== null && !RoutePattern::withinLimits($name, false))) {
            return false;
        }

        return !$this->server->enabled() || $config->excludedRoutes->matches($path, $name);
    }

    public static function rawPath(Request $request): string
    {
        $uri = $request->server->get('REQUEST_URI');
        if (is_string($uri) && $uri !== '') {
            if (str_starts_with($uri, '/')) {
                return explode('?', $uri, 2)[0];
            }
            $path = parse_url($uri, PHP_URL_PATH);
            if (is_string($path)) {
                return $path;
            }
        }

        return $request->getPathInfo();
    }

    /**
     * Path relative to api_mount (SPEC 4.7), or null outside the mount, where no list matches.
     */
    public static function appPath(string $rawPath, string $mount): ?string
    {
        $path = PathNormalizer::normalize($rawPath);
        if ($mount === '') {
            return $path;
        }
        if ($path !== $mount && !str_starts_with($path, $mount . '/')) {
            return null;
        }
        $path = substr($path, strlen($mount));

        return $path === '' ? '/' : $path;
    }
}
