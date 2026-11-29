<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Concerns;

use Illuminate\Http\Request;
use Sealcomms\Laravel\Sealcomms;

/**
 * For login / logout controllers.
 */
trait AttachesSealcommsBinding
{
    protected function attachSealcommsBinding(Request $request, mixed $session): bool
    {
        return app(Sealcomms::class)->attach($request, $session);
    }

    protected function detachSealcommsBinding(mixed $session): void
    {
        app(Sealcomms::class)->detach($session);
    }
}
