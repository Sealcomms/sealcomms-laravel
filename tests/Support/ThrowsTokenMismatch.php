<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Support;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;

/**
 * Stands for a group middleware that refuses before the action, like VerifyCsrfToken (419).
 */
final class ThrowsTokenMismatch
{
    public function handle(Request $request, Closure $next): mixed
    {
        if ($request->hasHeader('x-test-csrf')) {
            throw new TokenMismatchException('CSRF token mismatch at ' . __FILE__);
        }

        return $next($request);
    }
}
