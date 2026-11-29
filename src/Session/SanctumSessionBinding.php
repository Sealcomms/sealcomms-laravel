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
use Sealcomms\Encoding\Base64;
use Sealcomms\Laravel\Contracts\SessionBinding;
use Sealcomms\Session\ResolvedSession;

/**
 * Session binding on Sanctum personal access tokens: the session id is the token id and the
 * binding is stored encrypted with the application key in a column of the token row, so it is
 * deleted together with the token.
 */
final class SanctumSessionBinding implements SessionBinding
{
    public function __construct(
        private readonly Encrypter $encrypter,
        private readonly string $column = 'sealcomms_binding',
        private readonly ?int $expirationMinutes = null,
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
        $binding = $this->decrypt($token->getAttribute($this->column));
        if ($binding === null) {
            return null;
        }

        return new ResolvedSession((string) $token->getKey(), $binding, self::nullableString($token->getAttribute('tokenable_id')));
    }

    public function attach(string $sessionId, #[\SensitiveParameter] string $binding): void
    {
        $this->query()->whereKey($sessionId)->update([
            $this->column => $this->encrypter->encryptString(Base64::encode($binding)),
        ]);
    }

    public function detach(string $sessionId): void
    {
        $this->query()->whereKey($sessionId)->update([$this->column => null]);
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

    private function decrypt(mixed $stored): ?string
    {
        if (!is_string($stored) || $stored === '') {
            return null;
        }
        try {
            return Base64::decodeLength($this->encrypter->decryptString($stored), 32);
        } catch (DecryptException) {
            return null;
        }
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
