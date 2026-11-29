<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Contracts;

use Illuminate\Http\Request;
use Sealcomms\Session\ResolvedSession;

/**
 * Laravel side of the session binding contract (SPEC 7.7, NOTES 2.2).
 *
 * Store the 32-byte binding and the BFF client id encrypted at rest, beside the session.
 * resolve() returns null for no session, an expired or revoked session, a binding that cannot
 * be decrypted, or a record stored before the BFF client was recorded.
 */
interface SessionBinding
{
    public function resolve(Request $request): ?ResolvedSession;

    /**
     * Called by the login action (a handshake route) once the session exists.
     * $bffClient is the verified BFF client of the login, null for direct access.
     */
    public function attach(string $sessionId, #[\SensitiveParameter] string $binding, ?string $bffClient): void;

    /**
     * After host authentication: true when the request was authenticated by the session
     * resolve() returned (e.g. the token, not a session cookie of another user).
     */
    public function confirm(Request $request, string $sessionId): bool;

    /**
     * Logout or revocation.
     */
    public function detach(string $sessionId): void;

    /**
     * Session id of a host session object (e.g. a token), or null when not recognized.
     */
    public function sessionId(mixed $session): ?string;
}
