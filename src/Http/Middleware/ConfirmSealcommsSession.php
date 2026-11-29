<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Sealcomms\Http\Attributes;
use Sealcomms\Laravel\Contracts\SessionBinding;
use Sealcomms\Laravel\Http\LaravelHandler;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs after host authentication (alias "sealcomms.confirm", priority after AuthenticatesRequests):
 * the authenticated session must be the one the sealcomms middleware resolved the binding from
 * (SessionBinding::confirm). A mismatch stops the request before the action; the sealcomms
 * middleware answers it with a clear 401 missing_key and an incident. A session request that
 * never reached this step is refused too (fail closed).
 */
final class ConfirmSealcommsSession
{
    public function __construct(private readonly SessionBinding $sessions)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $sessionId = $request->attributes->get(Attributes::SESSION_ID);
        if (is_string($sessionId)) {
            if (!$this->sessions->confirm($request, $sessionId)) {
                $request->attributes->set(LaravelHandler::SESSION_NOT_CONFIRMED, true);

                return new Response('', 401);
            }
            $request->attributes->set(LaravelHandler::SESSION_CONFIRMED, true);
        }

        return $next($request);
    }
}
