<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Support;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;

final class AlwaysTokenMismatch
{
    public function handle(Request $request, Closure $next): mixed
    {
        throw new TokenMismatchException('CSRF token mismatch in ' . self::class);
    }
}
