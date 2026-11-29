# sealcomms-laravel

Laravel adapter of **Sealcomms** (`sealcomms-v1`, spec draft 1.3.0). Sealcomms is an end-to-end sealed transport between a browser, an optional BFF and your Laravel API. Request and response contents are sealed in the browser and opened only by the API, and the other way round. Proxies, the BFF, access logs and browser developer tools see only ciphertext.

The protocol is defined in [`sealcomms-spec`](https://github.com/Sealcomms/sealcomms-spec) (`SPEC.md`). The cryptography and the request pipeline live in the framework-agnostic core [`sealcomms-php`](https://github.com/Sealcomms/sealcomms-php). This package wires the core into Laravel:

- an auto-discovered service provider;
- a config file that maps every `SEALCOMMS_*` variable;
- the `sealcomms` and `sealcomms.confirm` middleware, and the four endpoint routes;
- a nonce store on a dedicated Redis connection;
- a Sanctum session binding bound to the BFF client of the login;
- incidents dispatched as Laravel events;
- Artisan commands, including a scheduled prune of temporary files.

Requirements:

- PHP >= 8.2 with `ext-sodium`
- Laravel 11 or 12
- Redis for the nonce store in production, reached through `ext-redis` (phpredis) or `predis/predis`
- Laravel Sanctum, for the default session binding

## 5-minute install

### 1. Install the package

Once the packages are published:

```bash
composer require santosalan/sealcomms-laravel
```

While the GitHub repositories are private, declare **both** of them as `vcs` repositories in your application's `composer.json`. Then require the `1.0` development line:

```json
"repositories": [
    { "type": "vcs", "url": "git@github.com:Sealcomms/sealcomms-php.git" },
    { "type": "vcs", "url": "git@github.com:Sealcomms/sealcomms-laravel.git" }
],
"minimum-stability": "dev",
"prefer-stable": true
```

```bash
composer require "santosalan/sealcomms-laravel:^1.0@dev" "santosalan/sealcomms-php:dev-main as 1.0.x-dev"
```

The adapter requires the core as `^1.0@dev` and aliases its own `main` branch to `1.0.x-dev`. The `as 1.0.x-dev` inline alias is only needed until the core repository declares the same branch alias. To work from local checkouts, use `path` repositories that point at the two directories instead of `vcs`.

If PHP has no `ext-redis`, install Predis and tell Laravel to use it:

```bash
composer require predis/predis
```

```dotenv
REDIS_CLIENT=predis
```

A fresh Laravel 12 defaults to `REDIS_CLIENT=phpredis`.

### 2. Sanctum, then publish the config and the migration

The default session binding stores the binding on Sanctum personal access tokens.

1. If the API does not use Sanctum yet, run `php artisan install:api`.
2. Add the `Laravel\Sanctum\HasApiTokens` trait to your `User` model.
3. Publish the config and the migration, then migrate:

```bash
php artisan vendor:publish --tag=sealcomms-config
php artisan vendor:publish --tag=sealcomms-migrations
php artisan migrate
```

The migration adds two nullable columns to `personal_access_tokens`:

- `sealcomms_binding`: the encrypted binding record;
- `sealcomms_bff_client`: the BFF client of the login.

### 3. Generate the keys

The command prints the values and stores nothing:

```bash
php artisan sealcomms:generate-keys               # transport and signing keys
php artisan sealcomms:generate-keys --bff=web     # one secret per BFF client (when a BFF calls the API)
```

Paste the printed lines into `.env`:

```dotenv
SEALCOMMS_TRANSPORT_KEY=...
SEALCOMMS_SIGNING_KEY=...
SEALCOMMS_BFF_CLIENTS=web
SEALCOMMS_BFF_SECRET_WEB=...                       # give it to the BFF as SEALCOMMS_BFF_SECRET (with SEALCOMMS_BFF_CLIENT_ID=web)
SEALCOMMS_TRUSTED_PROXIES=10.0.0.10,10.0.0.20      # the front proxy and the BFF
```

The command also prints the **signing public key**. Pin it in your clients (`pinnedSigningKeys`).

To write the values into `.env` yourself, run `--write`. It asks for confirmation first, and warns you when it would replace an existing transport key, because that ends every session.

### 4. The dedicated nonce store

The nonce store must be shared by all API instances. It must also be **dedicated**: it cannot share a Redis connection (host, port, database and user) with the cache, session or queue store. In production its `maxmemory-policy` must be `noeviction`. Either problem makes the state `misconfigured`.

By default the adapter uses the Redis connection `sealcomms`. If `config/database.php` does not define it, the adapter creates it from `SEALCOMMS_REDIS_*`, falling back to `REDIS_*`, with database index `3`. You can also define it explicitly:

```php
// config/database.php, inside 'redis' => [...]
'sealcomms' => [
    'url' => env('SEALCOMMS_REDIS_URL'),
    'host' => env('SEALCOMMS_REDIS_HOST', env('REDIS_HOST', '127.0.0.1')),
    'username' => env('SEALCOMMS_REDIS_USERNAME', env('REDIS_USERNAME')),
    'password' => env('SEALCOMMS_REDIS_PASSWORD', env('REDIS_PASSWORD')),
    'port' => env('SEALCOMMS_REDIS_PORT', env('REDIS_PORT', '6379')),
    'database' => env('SEALCOMMS_REDIS_DB', '3'),   // not the index of 'default' (0) or 'cache' (1)
],
```

Configure the Redis server with persistence and `maxmemory-policy noeviction`. Evicted nonces would re-open replays.

For development, or without Redis, set `SEALCOMMS_NONCE_STORE` to the name of a `config/cache.php` store:

- `array` or `file` locally, with `SEALCOMMS_REQUIRE_SHARED_STORE=false`;
- `database`, which is shared and never evicts.

### 5. Protect your routes

```php
// routes/api.php
Route::sealcomms()->group(function () {              // middleware: sealcomms + sealcomms.confirm
    Route::post('/v1/auth/login', [AuthController::class, 'login']);
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/v1/auth/logout', [AuthController::class, 'logout']);
        Route::apiResource('/v1/notes', NoteController::class);
    });
});
```

The middleware priority puts each one where it belongs:

- `sealcomms` runs **before** authentication. A protected route without a session answers `401 missing_key`, not the guard's own 401.
- `sealcomms.confirm` runs **right after** authentication. It checks that the authenticated token is the token the binding was resolved from. Without this check, a victim's Sanctum session cookie combined with an attacker's own token and binding would run the action as the victim (security review M5). A mismatch answers `401 missing_key` before the action runs.

To seal the whole `api` group instead, register both in `bootstrap/app.php`:

```php
->withMiddleware(function (Middleware $middleware) {
    $middleware->api(prepend: [\Sealcomms\Laravel\Http\Middleware\SealcommsMiddleware::class]);
    $middleware->appendToGroup('api', \Sealcomms\Laravel\Http\Middleware\ConfirmSealcommsSession::class);
})
```

Declare the routes that consume a handshake in `config/sealcomms.php`. They are your login route and any other unauthenticated action whose input must be sealed. Use **path patterns**: clients match paths only, and both lists must be identical on the client.

```php
'handshake_routes' => ['/v1/auth/login', '/v1/auth/password-reset'],   // relative to mount_path (/api)
'excluded_routes'  => ['/v1/webhooks/**'],
```

Route patterns follow SPEC 4.6:

- A pattern starting with `/` matches request paths. Any other pattern matches Laravel route names, which only the server knows.
- `*` matches one non-empty segment, `**` matches zero or more segments, and `{name}` captures one segment.
- An invalid pattern makes the state `misconfigured`.

### 6. Attach the binding at login and detach it at logout

```php
use Illuminate\Support\Facades\Auth;
use Sealcomms\Laravel\Facades\Sealcomms;

public function login(Request $request)
{
    $credentials = $request->validate(['email' => 'required|email', 'password' => 'required']);
    abort_unless(Auth::once($credentials), 422);    // no session cookie: the token is the session

    $token = Auth::user()->createToken('web');
    Sealcomms::attach($request, $token);         // stores the binding and the BFF client; false in plain state

    return ['token' => $token->plainTextToken];  // server_time is added inside the sealed answer
}

public function logout(Request $request)
{
    $token = $request->user()->currentAccessToken();
    Sealcomms::detach($token);
    $token->delete();                             // the binding columns go with the row

    return response()->noContent();
}
```

You can use the `Sealcomms\Laravel\Concerns\AttachesSealcommsBinding` trait instead of the facade. It provides `$this->attachSealcommsBinding($request, $token)` and `$this->detachSealcommsBinding($token)`.

### 7. BFF route allowlist (required in production)

Every BFF client needs a list of the browser route to API route pairs it may sign:

- A pair that is not in the list is refused with `403 route_not_allowed`.
- In production, a client without an entry makes the state `misconfigured`.
- Outside production, a client without an entry may use every route, and `sealcomms:check` warns about it.

`api` patterns are full request paths, mount path included.

```php
'bff_routes' => [
    'web' => [
        ['browser' => 'POST /api/login',      'api' => 'POST /api/v1/auth/login'],
        ['browser' => 'GET /api/notes',       'api' => 'GET /api/v1/notes'],
        ['browser' => 'PUT /api/notes/{id}',  'api' => 'PUT /api/v1/notes/{id}'],
    ],
],
```

A session belongs to the BFF client that performed the login. Using it directly, or through another client, is refused with `403 client_mismatch`.

### 8. Check the configuration

```bash
php artisan sealcomms:check
```

The command shows, among others:

- key ids;
- the nonce store, whether it is dedicated, and its eviction policy;
- the parameters;
- the binding columns;
- any problems, and the transport state.

It exits non-zero when something fails.

That is all: encryption is **ON** by default.

## How it works

Every request that reaches the `sealcomms` middleware goes through the pipeline of SPEC 7.1:

- **Endpoints.** The middleware answers the endpoints itself:
  - `GET details`
  - `POST handshake`
  - `POST client-incidents`
  - the sealed `POST incidents`

  They live under `mount_path`, so the defaults are `/api/sealcomms/...`. All answers carry `cache-control: no-store`.
- **Pass-through.** Excluded routes are passed through untouched, and so is everything while the server is in the plain (disabled) state.
- **Protected routes**, in order:
  1. Resolve the binding: the handshake on a handshake route, the session otherwise.
  2. Refuse `HEAD` with `405 unsupported_method`. Laravel routes `HEAD` to `GET` actions, so this check runs before the action.
  3. Select the carrier, then open the payload within the ±1 minute window.
  4. Check the route, the BFF signature, the BFF allowlist and the session's client.
  5. Register the nonce. A replay answers `409`.
  6. Replace the request input with the decrypted input.
  7. Authenticate, then confirm that the authenticated token is the resolved session.
  8. Run the action.
  9. Seal the response.
- **Rejections** happen before your controller runs. They answer with the clear error body of SPEC 5.6 and emit an incident.

What your controllers see:

- `$request->input()`, `$request->all()`, `$request->json()` and `$request->getContent()` hold the decrypted input. A raw sealed body gets its original content type.
- **Input normalization (SPEC 7.6).** `TrimStrings` and `ConvertEmptyStringsToNull` run again over the decrypted input. These are the ones in your global middleware, or subclasses of them. They run on the real request, so their `except` lists and `skipWhen()` callbacks apply. Fields named in `password_fields` are never altered, at any depth.
- **Uploads** become ordinary `Illuminate\Http\UploadedFile` instances at their original field names. `validate`, `store()` and `storeAs()` work as usual.
- **Temporary files.** The decrypted files live in a private directory (`storage/app/sealcomms-tmp`, mode `0700`). They are deleted:
  - when the request ends;
  - by a terminate/shutdown sweep after a crash;
  - by the hourly `sealcomms:prune-temp` schedule.

  Store or copy them inside the request; a queued job cannot read the temporary path. PHP and web server upload limits apply to the **encrypted** size, which is 17 bytes per 64 KiB block plus multipart overhead.
- **Request helpers:** `Sealcomms::opened($request)`, `isSealed()`, `sessionId()`, `bffClient()`.

What leaves the middleware:

- **JSON and other non-file answers**, including validation errors, 401/403 from guards, 204 and redirects, become sealed JSON. The wire carries `HTTP 200` with `{"response": R}`. The real status travels inside the envelope. So do the allowlisted `response_headers` (`location`, `content-disposition`, `retry-after`, ...): they are removed from the wire. Your other headers and cookies stay on the wire.
- **Downloads** become one encrypted segment per request, with the descriptor in `x-sealcomms-envelope`. This covers:
  - `response()->download()`;
  - `streamDownload()` and `Storage::download()`;
  - any non-JSON 2xx body.

  JSON-typed answers are never downloads.
- **Direct web-server file serving** (`X-Accel-Redirect`, `X-Sendfile`) is refused with `500 unsupported_response`.

## Configuration

All keys live in `config/sealcomms.php`. The environment variables use the reference names of the spec.

| Key | Env | Default | Rule |
| --- | --- | --- | --- |
| `enabled` | `SEALCOMMS_ENABLED` | absent = ON | Only an explicit `false`/`0`/`off`/`no` disables, and only outside production. In production it stays ON and raises `production_disable_attempt`. |
| `environment` | `APP_ENV` | `null` = `APP_ENV` | SPEC 4.4: every name except exactly `local`, `testing` and `development` is production, including `staging` and an empty name. |
| `transport_key` | `SEALCOMMS_TRANSPORT_KEY` | required | Base64 of a 32-byte X25519 secret. |
| `signing_key` | `SEALCOMMS_SIGNING_KEY` | required in production | Base64 of a 64-byte Ed25519 secret. |
| `signing_next_key` / `signing_previous_public_key` | `SEALCOMMS_SIGNING_NEXT_KEY` / `SEALCOMMS_SIGNING_PREVIOUS_PUBLIC_KEY` | empty | Rotation (13.6). |
| `bff_clients` | `SEALCOMMS_BFF_CLIENTS` + `SEALCOMMS_BFF_SECRET_<ID>` | none | Ids `^[a-z0-9][a-z0-9_-]{0,31}$`. Secrets are at least 32 bytes and pairwise distinct. |
| `bff_routes` | — | `[]` | Per-client allowlist of browser to API route pairs. Required for every client in production. |
| `require_route_signature` | `SEALCOMMS_REQUIRE_ROUTE_SIGNATURE` | `false` | `true` refuses direct API access with `403 route_signature_required`. |
| `nonce_store` | `SEALCOMMS_NONCE_STORE` | `redis` | `redis` is the dedicated Redis connection. Any other value names a `config/cache.php` store. |
| `redis_connection` / `redis.*` | `SEALCOMMS_REDIS_CONNECTION`, `SEALCOMMS_REDIS_HOST/PORT/DB/USERNAME/PASSWORD/URL` | `sealcomms`, database `3` | The connection is created when `config/database.php` lacks it. |
| `nonce_store_shared` | — | auto | Overrides the shared detection for cache stores. |
| `require_shared_store` | `SEALCOMMS_REQUIRE_SHARED_STORE` | `true` | `false` is honoured only outside production. |
| `host_store_identities` | — | `[]` | Extra identities the nonce store must differ from. The cache, session and queue stores are always added. |
| `rate_limit_store` | — | — | Cache store for Laravel's `RateLimiter`. Without it, limits are counted on the dedicated nonce store, or on the cache store named by `nonce_store`. |
| `handshake_ttl` | `SEALCOMMS_HANDSHAKE_TTL` | `120` | 30..300 s |
| `handshake_per_minute` | `SEALCOMMS_HANDSHAKE_PER_MINUTE` | `5` | >= 1, per client rate key (IPv4, or IPv6 /64) |
| `handshake_max_outstanding` | `SEALCOMMS_HANDSHAKE_MAX_OUTSTANDING` | `10000` | >= 100; global cap on handshakes issued and not consumed |
| `replay_ttl` | `SEALCOMMS_REPLAY_TTL` | `240` | >= 240 s |
| `segment_mib` / `parallel_segments` | `SEALCOMMS_SEGMENT_MIB` / `SEALCOMMS_PARALLEL_SEGMENTS` | `4` / `2` | 1..16 / 1..8 |
| `prelogin_reports_per_minute` / `session_reports_per_minute` | `SEALCOMMS_PRELOGIN_REPORTS_PER_MINUTE` / `SEALCOMMS_SESSION_REPORTS_PER_MINUTE` | `5` / `6` | >= 1 |
| `skew_probe_minutes` | `SEALCOMMS_SKEW_PROBE_MINUTES` | `10` | 0..60; 0 and 1 disable the probe |
| `trusted_proxies` | `SEALCOMMS_TRUSTED_PROXIES` | empty | IPs/CIDRs of the front proxy and the BFF |
| `trusted_proxies_apply_to_laravel` | — | `true` | Hand the same list to Laravel's `TrustProxies`. |
| `mount_path` | `SEALCOMMS_MOUNT_PATH` | `/api` | API mount point, which is the path of the client's `apiBase`. |
| `endpoints.*` | — | `/sealcomms/details`, `/handshake`, `/client-incidents`, `/incidents` | Relative to `mount_path`. |
| `routes.register` / `routes.middleware` | — | `true` / `[]` | Endpoint routes. |
| `handshake_routes` / `excluded_routes` | — | `[]` | Path patterns (4.6), identical on the client. |
| `published_exclusions` | — | `[]` | Browser-facing path patterns clients may send in plain. They are signed in the details statement. |
| `response_headers` | — | `location`, `content-disposition`, `content-language`, `retry-after`, `x-total-count` | Headers sealed into the envelope. `set-cookie` and hop-by-hop headers are refused. |
| `handshake_server_time` | — | `true` | `server_time` in the sealed login answer. |
| `password_fields` | — | `password`, `password_confirmation`, `current_password`, `new_password` | Never normalized. |
| `normalizers` | — | `null` (global `TrimStrings` / `ConvertEmptyStringsToNull`) | `[]` turns normalization off. |
| `session_binding` | — | `SanctumSessionBinding` | Class implementing `Sealcomms\Laravel\Contracts\SessionBinding`. |
| `sanctum.column` / `sanctum.bff_client_column` | — | `sealcomms_binding` / `sealcomms_bff_client` | Token row columns. |
| `incidents.log` / `incidents.log_channel` / `incidents.state_path` | `SEALCOMMS_LOG_CHANNEL` | `true` / default / `storage/framework/sealcomms/incidents` | See [Incidents](#incidents). |
| `temp_dir` / `temp_prune_minutes` / `schedule_prune` | — | `storage/app/sealcomms-tmp` / `60` / `true` | Decrypted uploads. |
| `watch.interval` / `watch.failures` | — | `30` / `2` | `sealcomms:watch`. |

Invalid values never fall back silently. They make the state `misconfigured`:

- `details` answers `misconfigured`;
- every protected route and the handshake answer `503 misconfigured`;
- `sealcomms:check` lists the problem.

The config file works with `php artisan config:cache`. Run `config:clear` after editing `.env`.

## Reverse proxy and trusted proxies

- **List both hops.** Put the front proxy **and** the BFF in `SEALCOMMS_TRUSTED_PROXIES`.
  - Sealcomms reads `X-Forwarded-Host`, `X-Forwarded-Proto` and `X-Forwarded-For` only when the immediate peer is in that list. It uses them for the audience, the client IP and the rate key. The client IP is found by walking `X-Forwarded-For` from the right; IPv6 is keyed by its /64.
  - The same list is handed to Laravel's `TrustProxies` (`trusted_proxies_apply_to_laravel`), so `$request->ip()` and the URL scheme agree with Sealcomms.
  - If you already configure `$middleware->trustProxies(at: ...)`, keep the two lists identical.
- **Route headers and forwarded host.** The proxy must strip `x-sealcomms-client`, `x-sealcomms-route` and `x-sealcomms-route-signature` from browser requests. It must set `Host` and `X-Forwarded-Host` to the public host, including a non-default port, and overwrite `X-Forwarded-For`.
- **Caching and logging.** Never cache the details or handshake endpoints, and do not log `x-sealcomms-proof` or request bodies.
- **TLS is still mandatory.**

## Session binding

The default `SanctumSessionBinding` works like this:

- **Storage.** The session id is the personal access token id. The binding and the BFF client of the login are stored as one encrypted record (`APP_KEY`) in `sealcomms_binding`. The client id is also kept in clear in `sealcomms_bff_client`, for your queries; the encrypted record is authoritative.
- **No session.** These cases all resolve to "no session" and answer `401 missing_key`:
  - an expired token (`expires_at` or `sanctum.expiration`);
  - a revoked or deleted token;
  - an undecryptable record;
  - a record written before the BFF client was recorded. Users log in again after upgrading.
- **Confirmation.** `confirm()` requires the authenticated user's `currentAccessToken()` to be that same token. A request authenticated by a session cookie, which has a `TransientToken`, is refused on protected routes.

### Other guards

Implement `Sealcomms\Laravel\Contracts\SessionBinding` and set `session_binding` to your class. The class is resolved from the container. The example below covers cookie sessions:

```php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Sealcomms\Laravel\Contracts\SessionBinding;
use Sealcomms\Session\ResolvedSession;

final class WebSessionBinding implements SessionBinding
{
    public function resolve(Request $request): ?ResolvedSession
    {
        if (!$request->hasSession()) {
            return null;
        }
        try {
            $record = json_decode(Crypt::decryptString((string) $request->session()->get('sealcomms.binding')), true);
        } catch (\Throwable) {
            return null;                                            // undecryptable = absent
        }
        $binding = base64_decode((string) ($record['b'] ?? ''), true);
        if (!is_array($record) || !array_key_exists('c', $record) || strlen((string) $binding) !== 32) {
            return null;
        }

        return new ResolvedSession($request->session()->getId(), $binding, (string) $request->session()->get('sealcomms.user'), $record['c']);
    }

    public function attach(string $sessionId, string $binding, ?string $bffClient): void
    {
        session()->put('sealcomms.binding', Crypt::encryptString(json_encode(['b' => base64_encode($binding), 'c' => $bffClient])));
        session()->put('sealcomms.user', (string) auth()->id());
    }

    public function confirm(Request $request, string $sessionId): bool
    {
        return $request->session()->getId() === $sessionId
            && (string) $request->user()?->getAuthIdentifier() === $request->session()->get('sealcomms.user');
    }

    public function detach(string $sessionId): void
    {
        session()->forget(['sealcomms.binding', 'sealcomms.user']);
    }

    public function sessionId(mixed $session): ?string
    {
        return session()->getId();
    }
}
```

The `sealcomms` middleware runs after `StartSession`. In the login action, call `$request->session()->regenerate()` **before** `Sealcomms::attach($request, null)`.

## Incidents

Every incident of SPEC 12 is dispatched as one typed event, `Sealcomms\Laravel\Events\IncidentOccurred`. The event exposes:

- `type`;
- `severity` (`critical`, `high`, `medium` or `low`);
- `state` (`raise`/`clear` for state incidents, else `null`);
- `incident->verified`, `incident->code`, `incident->httpStatus`, `incident->context`;
- `toArray()`.

The context never holds keys, tokens, nonces, payloads or decrypted content.

**State incidents** (`misconfigured`, `replay_store_unavailable`) keep their open state in a directory shared by every worker of the host, `incidents.state_path`. The directory is independent of Redis, so the state survives across PHP-FPM requests:

- while the incident stays open, a raise is emitted at most once a minute;
- the first successful request after a raise emits exactly one clear;
- `production_disable_attempt` is emitted at most once an hour.

The directory is local to each host, so a fleet of N hosts emits at most N raises and N clears. Dedupe them in your listener if you need fleet-wide aggregation.

| Type | Severity | Source |
| --- | --- | --- |
| `production_disable_attempt` | critical | `SEALCOMMS_ENABLED=false` in production |
| `misconfigured` | critical, state | configuration problems. No library clear; the host decides. |
| `replay_store_unavailable` | critical, state | nonce store errors. Raised once a minute while open, cleared by the first successful request after a raise, or by `sealcomms:watch`. |
| `route_signature_invalid`, `route_signature_missing`, `route_not_allowed`, `bff_client_mismatch` | high | BFF signature wrong or missing, pair outside `bff_routes`, session used through another client |
| `replayed`, `handshake_invalid`, `handshake_rate_limited`, `unsupported_response` | high | — |
| `client_response_invalid` | high | session reports (`/sealcomms/incidents`) |
| `handshake_signature`, `details_signature`, `downgrade_attempt` | high | pre-login reports (unverified, truncated IP) |
| `decrypt_failed`, `route_mismatch`, `file_invalid`, `plain_request` | medium | — |
| `window_expired`, `missing_key`, `segment_out_of_range` | low | — |

Uploads refused by PHP limits answer `413 payload_too_large` or `400 upload_failed`, without an incident.

The default listener writes each event to the log. The channel is `SEALCOMMS_LOG_CHANNEL`, or the default channel. Critical events log at `critical`, high at `error`, medium at `warning`, low at `info`, and clears at `notice`. Nothing is stored and nobody is notified by default. To add that, register your own listener:

```php
Event::listen(IncidentOccurred::class, function (IncidentOccurred $e) {
    SealcommsIncident::create($e->toArray());
    if ($e->severity === \Sealcomms\Incident\Severity::Critical && $e->isRaise()) {
        Notification::route('mail', config('app.security_mail'))->notify(new SecurityAlert($e->toArray()));
    }
});
```

Notification of `replay_store_unavailable` must not depend on the nonce store. If your queue uses Redis, it is a different connection from the dedicated one, but do not queue this notification at all if both run on the same Redis server.

## Artisan commands and scheduler

| Command | What it does |
| --- | --- |
| `sealcomms:generate-keys [--transport] [--signing] [--next] [--bff=web,admin] [--write] [--force]` | Prints new keys, key ids and the signing public key to pin. It writes `.env` only with `--write`, after confirmation. |
| `sealcomms:check [--no-probe]` | Configured check of SPEC 4.5, plus nonce store dedication and `maxmemory-policy`, and the binding columns. It never prints secrets and exits non-zero on failure. |
| `sealcomms:watch [--interval=30] [--failures=2] [--iterations=0]` | Optional watchdog for the nonce store, which raises and clears `replay_store_unavailable`. While disabled or misconfigured it idles instead of exiting. |
| `sealcomms:prune-temp [--minutes=60]` | Deletes decrypted uploads that crashed workers left behind. |

`sealcomms:prune-temp` is registered hourly on Laravel's scheduler (`schedule_prune`). Make sure the scheduler runs:

```cron
* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
```

## FAQ

**Can I turn it off locally?**
Yes. Set `SEALCOMMS_ENABLED=false` with `APP_ENV=local`, `testing` or `development`. Any other environment name counts as production, and there the flag is ignored and an incident is raised.

**Why does my client get `401 missing_key` instead of my 401 JSON?**
On protected routes, the middleware answers before the guard when no session or binding is found. It also answers after the guard when the authenticated token is not the resolved session. Clients end the session on `missing_key`.

**My response is a 422 / 204 / redirect: does it still work?**
Yes. The wire status is always 200. The real status and the allowlisted headers, such as `location`, are inside the sealed envelope.

**How do I keep a third-party webhook outside the mechanism?**
Add its path pattern to `excluded_routes`, on the server and in the client configuration. Add it to `published_exclusions` too if browsers call it.

**Is it compatible with Octane?**
Yes. Per-request data travels in the request objects. The incident state lives on disk, and the temporary files are swept on terminate.

**How do I rotate the signing key?**
Follow SPEC 13.6:

1. Set `SEALCOMMS_SIGNING_NEXT_KEY` (`generate-keys --next`) and ship clients that pin both public keys.
2. Promote the next key, and set `SEALCOMMS_SIGNING_PREVIOUS_PUBLIC_KEY` to the old public key.
3. Remove the previous key later.

Sessions survive the rotation. Rotating the transport key ends every session.

## Development

```bash
composer install     # path repositories ../sealcomms-php and ../sealcomms-spec, versioned 1.0.x-dev
composer test
```

The suite runs on Orchestra Testbench with Sanctum and SQLite in memory, on Laravel 11 and 12. It drives the application like a browser client and checks the endpoints against the `sealcomms-spec` vectors. The Redis store is exercised through an in-memory Predis client.

Notes for the core and the spec are in [CORE-FEEDBACK.md](CORE-FEEDBACK.md) and [SPEC-FEEDBACK.md](SPEC-FEEDBACK.md).

## License

MIT, see [LICENSE](LICENSE).
