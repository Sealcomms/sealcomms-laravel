<?php

declare(strict_types=1);

namespace Sealcomms\Laravel;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Sealcomms\Config\Config;
use Sealcomms\Config\TransportState;
use Sealcomms\Http\Attributes;
use Sealcomms\Laravel\Contracts\SessionBinding;
use Sealcomms\Server\OpenedRequest;
use Sealcomms\Server\SealcommsServer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Host-facing helpers: attach the binding at login, detach it at logout, inspect the request.
 */
final class Sealcomms
{
    public function __construct(
        private readonly SealcommsServer $server,
        private readonly SessionBinding $sessions,
    ) {
    }

    /**
     * Attaches the binding of this handshake-route request, and the BFF client it came through,
     * to the new session (SPEC 7.7 step 6).
     * $session is a Sanctum NewAccessToken / token model / token id, or whatever the configured
     * SessionBinding recognizes. Returns false when the request carries no binding (plain state,
     * not a handshake route) so the call is safe in every state.
     */
    public function attach(Request $request, mixed $session): bool
    {
        $binding = $this->binding($request);
        $id = $this->sessions->sessionId($session);
        if ($binding === null || $id === null) {
            return false;
        }
        $client = $request->attributes->get(Attributes::BFF_CLIENT);
        $this->sessions->attach($id, $binding, is_string($client) && $client !== '' ? $client : null);

        return true;
    }

    /**
     * Deletes the binding of a session (logout, revocation). Delete the session itself as usual.
     */
    public function detach(mixed $session): void
    {
        $id = $this->sessions->sessionId($session);
        if ($id !== null) {
            $this->sessions->detach($id);
        }
    }

    public function binding(Request $request): ?string
    {
        $binding = $request->attributes->get(Attributes::BINDING);

        return is_string($binding) && strlen($binding) === 32 ? $binding : null;
    }

    public function opened(Request $request): ?OpenedRequest
    {
        $opened = $request->attributes->get(Attributes::OPENED);

        return $opened instanceof OpenedRequest ? $opened : null;
    }

    /**
     * True when the request was sealed and opened by the middleware.
     */
    public function isSealed(Request $request): bool
    {
        return $this->opened($request) !== null;
    }

    /**
     * Verified BFF client of the request, null for direct access.
     */
    public function bffClient(Request $request): ?string
    {
        $client = $request->attributes->get(Attributes::BFF_CLIENT);

        return is_string($client) && $client !== '' ? $client : null;
    }

    public function sessionId(Request $request): ?string
    {
        $id = $request->attributes->get(Attributes::SESSION_ID);

        return is_string($id) ? $id : null;
    }

    /**
     * Storage download with a strong etag when the filesystem has one (S3 object ETag), so segmented
     * downloads skip the content digest. Other disks get no ETag and the core digests the content once.
     *
     * @param array<string, string> $headers
     */
    public function download(FilesystemAdapter|string $disk, string $path, ?string $name = null, array $headers = []): StreamedResponse
    {
        $filesystem = is_string($disk) ? Storage::disk($disk) : $disk;
        $etag = self::strongEtag($filesystem, $path);
        if ($etag !== null && !array_key_exists('ETag', $headers)) {
            $headers['ETag'] = '"' . $etag . '"';
        }

        return $filesystem->download($path, $name, $headers);
    }

    public static function strongEtag(FilesystemAdapter $filesystem, string $path): ?string
    {
        $adapter = $filesystem->getAdapter();
        if (!str_contains($adapter::class, 'AwsS3')) {
            return null;
        }
        try {
            $etag = trim((string) $filesystem->checksum($path), '"');
        } catch (\Throwable) {
            return null;
        }

        return preg_match('/^[\x21\x23-\x7e]{1,128}$/', $etag) === 1 ? $etag : null;
    }

    public function state(): TransportState
    {
        return $this->server->state();
    }

    public function enabled(): bool
    {
        return $this->server->enabled();
    }

    public function config(): Config
    {
        return $this->server->config;
    }

    public function server(): SealcommsServer
    {
        return $this->server;
    }

    public function sessions(): SessionBinding
    {
        return $this->sessions;
    }
}
