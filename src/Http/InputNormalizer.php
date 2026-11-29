<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Http;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;

/**
 * Re-runs the application's own input normalization middleware over the decrypted input (SPEC 7.6).
 *
 * The middleware are resolved from the container and run on the real request, so their except
 * lists and skip callbacks apply. Fields named in password_fields are restored afterwards at any
 * depth, so they are never altered. Idempotent: the middleware are idempotent.
 */
final class InputNormalizer
{
    /**
     * @param list<string>|null $middleware null = the matching global middleware of the HTTP kernel
     */
    public function __construct(private readonly Container $container, private readonly ?array $middleware = null)
    {
    }

    /**
     * @param list<string> $passwordFields
     */
    public function normalize(Request $request, array $passwordFields): void
    {
        $classes = $this->middleware();
        if ($classes === []) {
            return;
        }
        $bag = $request->isJson() ? $request->json() : $request->request;
        $preserved = [];
        self::collect($bag->all(), $passwordFields, [], $preserved);

        $pass = static fn (Request $r): Request => $r;
        foreach ($classes as $class) {
            $instance = $this->container->make($class);
            $instance->handle($request, $pass);
        }

        if ($preserved !== []) {
            $bag = $request->isJson() ? $request->json() : $request->request;
            $data = $bag->all();
            foreach ($preserved as [$path, $value]) {
                self::restore($data, $path, $value);
            }
            $bag->replace($data);
        }
    }

    /**
     * @return list<string>
     */
    public function middleware(): array
    {
        if ($this->middleware !== null) {
            return array_values($this->middleware);
        }
        if (!$this->container->bound(Kernel::class)) {
            return [];
        }
        $kernel = $this->container->make(Kernel::class);
        if (!method_exists($kernel, 'getGlobalMiddleware')) {
            return [];
        }
        $out = [];
        foreach ($kernel->getGlobalMiddleware() as $entry) {
            if (!is_string($entry)) {
                continue;
            }
            $class = explode(':', $entry, 2)[0];
            if (is_a($class, TrimStrings::class, true) || is_a($class, ConvertEmptyStringsToNull::class, true)) {
                $out[] = $class;
            }
        }

        return $out;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string> $fields
     * @param list<array-key> $path
     * @param list<array{0: list<array-key>, 1: mixed}> $out
     */
    private static function collect(array $data, array $fields, array $path, array &$out): void
    {
        foreach ($data as $key => $value) {
            $current = [...$path, $key];
            if (is_string($key) && in_array($key, $fields, true)) {
                $out[] = [$current, $value];
            } elseif (is_array($value)) {
                self::collect($value, $fields, $current, $out);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<array-key> $path
     */
    private static function restore(array &$data, array $path, mixed $value): void
    {
        $key = array_shift($path);
        if ($path === []) {
            $data[$key] = $value;

            return;
        }
        if (!isset($data[$key]) || !is_array($data[$key])) {
            return;
        }
        self::restore($data[$key], $path, $value);
    }
}
