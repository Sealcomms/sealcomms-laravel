<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Contracts;

use Illuminate\Http\Request;
use Sealcomms\Session\ResolvedSession;

/**
 * Laravel side of the session binding contract (SPEC 7.7, NOTES 2.2).
 *
 * Store the 32-byte binding encrypted at rest, beside the session; resolve() returns null
 * for no session, an expired or revoked session, or a binding that cannot be decrypted.
 */
interface SessionBinding
{
    public function resolve(Request $request): ?ResolvedSession;

    /**
     * Called by the login action (a handshake route) once the session exists.
     */
    public function attach(string $sessionId, #[\SensitiveParameter] string $binding): void;

    /**
     * Logout or revocation.
     */
    public function detach(string $sessionId): void;

    /**
     * Session id of a host session object (e.g. a token), or null when not recognized.
     */
    public function sessionId(mixed $session): ?string;
}
