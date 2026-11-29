<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Session;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\Sanctum;
use Laravel\Sanctum\TransientToken;
use Sealcomms\Encoding\Base64;
use Sealcomms\Laravel\Contracts\SessionBinding;
use Sealcomms\Session\ResolvedSession;

/**
 * Session binding on Sanctum personal access tokens: the session id is the token id; the binding
 * and the BFF client of the login are stored encrypted with the application key in a column of the
 * token row (versioned record), so they are deleted together with the token. The client id is also
 * written in clear to its own column for queries; the encrypted record is authoritative.
 *
 * confirm() closes the stateful-cookie gap (security review M5): after authentication the user's
 * current access token must be the token the binding was resolved from. A request authenticated
 * by a session cookie (TransientToken) or by another token is refused.
 */
final class SanctumSessionBinding implements SessionBinding
{
    private const RECORD_VERSION = 2;

    public function __construct(
        private readonly Encrypter $encrypter,
        private readonly string $column = 'sealcomms_binding',
        private readonly ?int $expirationMinutes = null,
        private readonly string $bffClientColumn = 'sealcomms_bff_client',
    ) {
    }

    public function resolve(Request $request): ?ResolvedSession
    {
        $plain = $this->bearer($request);
        if ($plain === null) {
            return null;
        }
        $model = Sanctum::$personalAccessTokenModel;
        $token = $model::findToken($plain);
        if (!$token instanceof Model || !$this->isUsable($token)) {
            return null;
        }
        $record = $this->decrypt($token->getAttribute($this->column));
        if ($record === null) {
            return null;
        }

        return new ResolvedSession((string) $token->getKey(), $record['binding'], self::nullableString($token->getAttribute('tokenable_id')), $record['client']);
    }

    public function attach(string $sessionId, #[\SensitiveParameter] string $binding, ?string $bffClient): void
    {
        $record = json_encode(['v' => self::RECORD_VERSION, 'b' => Base64::encode($binding), 'c' => $bffClient], JSON_THROW_ON_ERROR);
        $this->query()->whereKey($sessionId)->update([
            $this->column => $this->encrypter->encryptString($record),
            $this->bffClientColumn => $bffClient,
        ]);
    }

    /**
     * False whenever a user is resolvable through a stateful session (Sanctum's web guards) or the
     * authenticated user carries a TransientToken, even when a bearer token is also present (N4).
     */
    public function confirm(Request $request, string $sessionId): bool
    {
        try {
            foreach ((array) config('sanctum.guard', ['web']) as $guard) {
                if (auth()->guard($guard)->user() !== null) {
                    return false;
                }
            }
            $user = $request->user();
        } catch (\Throwable) {
            return false;
        }
        if ($user === null) {
            return true;
        }
        $current = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
        if ($current instanceof TransientToken || !$current instanceof Model) {
            return false;
        }

        return (string) $current->getKey() === $sessionId;
    }

    public function detach(string $sessionId): void
    {
        $this->query()->whereKey($sessionId)->update([$this->column => null, $this->bffClientColumn => null]);
    }

    public function sessionId(mixed $session): ?string
    {
        if ($session instanceof NewAccessToken) {
            $session = $session->accessToken;
        }
        if ($session instanceof Model) {
            return self::nullableString($session->getKey());
        }
        if (is_int($session) || (is_string($session) && $session !== '')) {
            return (string) $session;
        }

        return null;
    }

    private function isUsable(Model $token): bool
    {
        $expiresAt = $token->getAttribute('expires_at');
        if ($expiresAt !== null && Carbon::parse($expiresAt)->isPast()) {
            return false;
        }
        $createdAt = $token->getAttribute('created_at');
        if ($this->expirationMinutes !== null && $createdAt !== null
            && Carbon::parse($createdAt)->lte(Carbon::now()->subMinutes($this->expirationMinutes))) {
            return false;
        }
        if (is_callable(Sanctum::$accessTokenAuthenticationCallback)) {
            return (bool) (Sanctum::$accessTokenAuthenticationCallback)($token, true);
        }

        return true;
    }

    private function bearer(Request $request): ?string
    {
        $callback = Sanctum::$accessTokenRetrievalCallback;
        $token = is_callable($callback) ? $callback($request) : $request->bearerToken();

        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * A record without the version marker was stored before the BFF client was recorded: no session.
     *
     * @return array{binding: string, client: string|null}|null
     */
    private function decrypt(mixed $stored): ?array
    {
        if (!is_string($stored) || $stored === '') {
            return null;
        }
        try {
            $record = json_decode($this->encrypter->decryptString($stored), true, 4);
        } catch (DecryptException) {
            return null;
        }
        if (!is_array($record) || ($record['v'] ?? null) !== self::RECORD_VERSION || !array_key_exists('c', $record)) {
            return null;
        }
        $binding = Base64::decodeLength($record['b'] ?? null, 32);
        $client = $record['c'];
        if ($binding === null || ($client !== null && (!is_string($client) || $client === ''))) {
            return null;
        }

        return ['binding' => $binding, 'client' => $client];
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<Model>
     */
    private function query(): \Illuminate\Database\Eloquent\Builder
    {
        $model = Sanctum::$personalAccessTokenModel;

        return $model::query();
    }

    private static function nullableString(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }
}
