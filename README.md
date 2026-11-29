# sealcomms-laravel

Laravel adapter of **Sealcomms** (`sealcomms-v1`). Sealcomms is an end-to-end sealed transport between a browser, an optional BFF and your Laravel API. Request and response contents are sealed in the browser and opened only by the API, and the other way round. Proxies, the BFF, access logs and browser developer tools see only ciphertext.

The protocol is defined in [`sealcomms-spec`](https://github.com/Sealcomms/sealcomms-spec) (`SPEC.md`). The cryptography and the request pipeline live in the framework-agnostic core [`sealcomms-php`](https://github.com/Sealcomms/sealcomms-php). This package wires the core into Laravel:

- an auto-discovered service provider;
- a config file that maps every `SEALCOMMS_*` variable;
- the `sealcomms` middleware and the four endpoint routes;
- a nonce store and rate limits on the Laravel cache;
- a Sanctum session binding;
- incidents dispatched as Laravel events;
- Artisan commands.

Requirements:

- PHP >= 8.2 with `ext-sodium`
- Laravel 11 or 12
- A shared cache store for nonces in production. Redis is the reference.
- Laravel Sanctum, for the default session binding.

## 5-minute install

### 1. Install the package

```bash
composer require santosalan/sealcomms-laravel
```

While the GitHub repositories are private, declare them as `vcs` repositories in your application's `composer.json`, then require the development branch:

```json
"repositories": [
    { "type": "vcs", "url": "git@github.com:Sealcomms/sealcomms-php.git" },
    { "type": "vcs", "url": "git@github.com:Sealcomms/sealcomms-laravel.git" }
]
```

```bash
composer require santosalan/sealcomms-laravel:dev-main santosalan/sealcomms-php:dev-main
```

### 2. Publish the config and the migration, then migrate

The migration adds a nullable `sealcomms_binding` column to Sanctum's `personal_access_tokens` table.

```bash
php artisan vendor:publish --tag=sealcomms-config
php artisan vendor:publish --tag=sealcomms-migrations
php artisan migrate
```

### 3. Generate the keys

The command prints the values and stores nothing:

```bash
php artisan sealcomms:generate-keys
```

Paste the printed lines into `.env`:

```dotenv
SEALCOMMS_TRANSPORT_KEY=...
SEALCOMMS_SIGNING_KEY=...
SEALCOMMS_NONCE_STORE=redis
SEALCOMMS_TRUSTED_PROXIES=10.0.0.0/8      # your reverse proxy / BFF addresses
```

The command also prints the **signing public key**. Pin it in your clients (`pinnedSigningKeys`).

To write the values into `.env` yourself, run `php artisan sealcomms:generate-keys --write`. It asks for confirmation first, and warns you when it would replace an existing transport key, because that ends every session.

### 4. Protect your routes

Add the middleware to the routes you want sealed. Excluded routes and the endpoints are handled inside the middleware.

```php
// routes/api.php
Route::sealcomms()->group(function () {              // same as Route::middleware('sealcomms')
    Route::post('/v1/auth/login', [AuthController::class, 'login']);
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/v1/auth/logout', [AuthController::class, 'logout']);
        Route::apiResource('/v1/notes', NoteController::class);
    });
});
```

To seal the whole `api` group instead, add the middleware in `bootstrap/app.php`:

```php
->withMiddleware(function (Middleware $middleware) {
    $middleware->api(prepend: [\Sealcomms\Laravel\Http\Middleware\SealcommsMiddleware::class]);
})
```

The middleware is registered in the priority list before authentication. A protected route without a session therefore answers `401 missing_key` (SPEC 15.9), not the guard's own 401.

Declare the routes that consume a handshake in `config/sealcomms.php`. They are your login route and any other unauthenticated action whose input must be sealed. The list must match the client's.

```php
'handshake_routes' => ['/v1/auth/login', 'password.reset'],   // path globs relative to mount_path, or route names
'excluded_routes'  => ['/v1/webhooks/*'],
```

### 5. Attach the binding at login and detach it at logout

```php
use Sealcomms\Laravel\Facades\Sealcomms;

public function login(Request $request)
{
    $credentials = $request->validate(['email' => 'required|email', 'password' => 'required']);
    abort_unless(Auth::attempt($credentials), 422);

    $token = $request->user()->createToken('web');
    Sealcomms::attach($request, $token);         // no-op (false) in plain state

    return ['token' => $token->plainTextToken];  // server_time is added inside the sealed answer
}

public function logout(Request $request)
{
    $token = $request->user()->currentAccessToken();
    Sealcomms::detach($token);
    $token->delete();                             // the binding column goes with the row

    return response()->noContent();
}
```

You can use the `Sealcomms\Laravel\Concerns\AttachesSealcommsBinding` trait instead of the facade. It provides `$this->attachSealcommsBinding($request, $token)` and `$this->detachSealcommsBinding($token)`.

### 6. Check the configuration

```bash
php artisan sealcomms:check
```

The command shows key ids, the nonce store, the parameters, any problems and the transport state. It also checks the binding column. It exits non-zero when something fails.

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
  2. Select the carrier, then open the payload within the ±1 minute window.
  3. Check the route and the BFF signature, then register the nonce. A replay answers `409`.
  4. Replace the request input with the decrypted input.
  5. Run the rest of the Laravel pipeline.
  6. Seal the response.
- **Rejections** happen before your controller runs. They answer with the clear error body of SPEC 5.6 and emit an incident.

What your controllers see:

- `$request->input()`, `$request->all()`, `$request->json()` and `$request->getContent()` hold the decrypted input.
- **Input normalization (SPEC 7.6).** `TrimStrings` and `ConvertEmptyStringsToNull` run again over the decrypted input. These are the ones in your global middleware, or subclasses of them. They are resolved from the container and run on the real request, so their `except` lists, `TrimStrings::except()` and `skipWhen()` callbacks apply. Fields named in `password_fields` are never altered, at any depth. Set `normalizers` to an explicit list, or to `[]` to turn normalization off.
- **Uploads** (multipart with encrypted parts) become ordinary `Illuminate\Http\UploadedFile` instances at their original field names (`doc`, `attachments[]`, ...). The `file` and `mimes` validation rules, `store()` and `storeAs()` work as usual. The decrypted temporary files are deleted when the request ends, so store or copy them inside the request. A queued job cannot read the temporary path.
- **Raw sealed bodies.** `getContent()` returns the decrypted bytes.
- **Request attributes:** `Sealcomms::opened($request)`, `Sealcomms::isSealed($request)`, `Sealcomms::sessionId($request)`.

What leaves the middleware:

- **JSON and other non-file answers**, including validation errors, 401/403 from guards, 204 and redirects, become sealed JSON. The wire carries `HTTP 200` with body `{"response": R}`. The real status travels inside the envelope (SPEC 1.2). Your headers and cookies are kept, except `content-*` and `transfer-encoding`.
- **Downloads** become one encrypted segment per request, with the descriptor in `x-sealcomms-envelope`. This covers:
  - `response()->download()`;
  - `response()->streamDownload()` and `Storage::download()`;
  - any 2xx answer with `content-disposition: attachment` or a non-JSON body.

  JSON-typed answers are never downloads. The `etag` is your `ETag` header or the SHA-256 of the content, so it is stable across segments.
- **Direct web-server file serving** (`X-Accel-Redirect`, `X-Sendfile`) is refused with `500 unsupported_response`, because it would bypass encryption.

## Configuration

All keys live in `config/sealcomms.php`. The environment variables use the reference names of the spec.

| Key | Env | Default | Rule |
| --- | --- | --- | --- |
| `enabled` | `SEALCOMMS_ENABLED` | absent = ON | Only an explicit `false`/`0`/`off`/`no` disables, and only outside production. In production it stays ON and raises `production_disable_attempt`. |
| `production_environments` | — | `['production']` | `APP_ENV` values treated as production. |
| `transport_key` | `SEALCOMMS_TRANSPORT_KEY` | required | Base64 of a 32-byte X25519 secret. |
| `signing_key` | `SEALCOMMS_SIGNING_KEY` | required in production | Base64 of a 64-byte Ed25519 secret (`seed \|\| public`). |
| `signing_next_key` | `SEALCOMMS_SIGNING_NEXT_KEY` | empty | Rotation: published, never signs. |
| `signing_previous_public_key` | `SEALCOMMS_SIGNING_PREVIOUS_PUBLIC_KEY` | empty | Rotation: previous public key. |
| `bff_clients` | `SEALCOMMS_BFF_CLIENTS` + `SEALCOMMS_BFF_SECRET_<ID>` | none | Ids `^[a-z0-9][a-z0-9_-]{0,31}$`. Secrets are at least 32 bytes and pairwise distinct. |
| `require_route_signature` | `SEALCOMMS_REQUIRE_ROUTE_SIGNATURE` | `false` | `true` refuses direct API access with `403 route_signature_required`. Needs at least one BFF client. |
| `nonce_store` | `SEALCOMMS_NONCE_STORE` | `redis` | Name of a store of `config/cache.php`. An unknown store makes the state misconfigured. |
| `nonce_store_shared` | — | auto | `redis`, `database`, `memcached` and `dynamodb` count as shared. Set a boolean to override the detection. |
| `require_shared_store` | `SEALCOMMS_REQUIRE_SHARED_STORE` | `true` | `false` is honoured only outside production. |
| `rate_limit_store` | — | the nonce store | Cache store of Laravel's `RateLimiter` for handshakes and reports. |
| `handshake_ttl` | `SEALCOMMS_HANDSHAKE_TTL` | `120` | 30..300 s |
| `handshake_per_minute` | `SEALCOMMS_HANDSHAKE_PER_MINUTE` | `5` | >= 1, per client IP |
| `replay_ttl` | `SEALCOMMS_REPLAY_TTL` | `180` | >= 180 s |
| `segment_mib` | `SEALCOMMS_SEGMENT_MIB` | `4` | 1..16 |
| `parallel_segments` | `SEALCOMMS_PARALLEL_SEGMENTS` | `2` | 1..8 |
| `prelogin_reports_per_minute` | `SEALCOMMS_PRELOGIN_REPORTS_PER_MINUTE` | `5` | >= 1, per IP |
| `session_reports_per_minute` | `SEALCOMMS_SESSION_REPORTS_PER_MINUTE` | `6` | >= 1, per session |
| `skew_probe_minutes` | `SEALCOMMS_SKEW_PROBE_MINUTES` | `10` | 0..60; 0 and 1 disable the probe. |
| `trusted_proxies` | `SEALCOMMS_TRUSTED_PROXIES` | empty | IPs/CIDRs allowed to set `x-forwarded-*`. Empty trusts nobody. |
| `trusted_proxies_apply_to_laravel` | — | `false` | Also hand the same list to Laravel's `TrustProxies`. |
| `mount_path` | `SEALCOMMS_MOUNT_PATH` | `/api` | API mount point. It is removed before endpoints and route patterns are matched, and it is the path of the client's `apiBase`. |
| `endpoints.*` | — | `/sealcomms/details`, `/sealcomms/handshake`, `/sealcomms/client-incidents`, `/sealcomms/incidents` | Relative to `mount_path`. |
| `routes.register` / `routes.middleware` | — | `true` / `[]` | Register the endpoint routes, with extra middleware. |
| `handshake_routes` | — | `[]` | Path globs (starting with `/`, relative to `mount_path`) or route names. |
| `excluded_routes` | — | `[]` | Same syntax. Must equal the client's list. |
| `handshake_server_time` | — | `true` | Add `server_time` to the sealed 2xx object answer of a handshake route. |
| `password_fields` | — | `password`, `password_confirmation`, `current_password`, `new_password` | Never normalized. |
| `normalizers` | — | `null` (global `TrimStrings` / `ConvertEmptyStringsToNull`) | Middleware re-run over the decrypted input. |
| `session_binding` | — | `SanctumSessionBinding` | Class implementing `Sealcomms\Laravel\Contracts\SessionBinding`. |
| `sanctum.column` | — | `sealcomms_binding` | Column of the token row. |
| `incidents.log` / `incidents.log_channel` | `SEALCOMMS_LOG_CHANNEL` | `true` / default channel | Default log listener. |
| `temp_dir` | — | system temp | Directory for decrypted uploads. |
| `watch.interval` / `watch.failures` | — | `30` / `2` | Defaults of `sealcomms:watch`. |

Invalid values never fall back silently. They make the state `misconfigured`:

- `details` answers `misconfigured`;
- every protected route and the handshake answer `503 misconfigured`;
- `sealcomms:check` lists the problem.

The config file is compatible with `php artisan config:cache`. Run `config:clear` after editing `.env`.

## Reverse proxy and trusted proxies

- **Audience and client IP.** Sealcomms computes both from `Host`. It reads `X-Forwarded-Host`, `X-Forwarded-Proto` and `X-Forwarded-For` only when the immediate peer is listed in `SEALCOMMS_TRUSTED_PROXIES`. This list is independent of Laravel's `TrustProxies`. The audience is the host the browser sees, with `:port` only when it is not the default port. Rate limits and incidents use the client IP.
- **BFF.** Behind a BFF, list the BFF as a trusted proxy. The BFF and the proxy in front of it must forward the public host, including a non-default port.
- **Route headers.** The proxy must strip `x-sealcomms-client`, `x-sealcomms-route` and `x-sealcomms-route-signature` from browser requests. It must also set `Host` and `X-Forwarded-Host` to the public host, and overwrite `X-Forwarded-For`.
- **Caching and logging.** Never cache the details or handshake endpoints, and do not log `x-sealcomms-proof` or request bodies.
- **TLS is still mandatory.**

## Session binding

The default `SanctumSessionBinding` works like this:

- The session id is the personal access token id.
- The binding is stored encrypted with `APP_KEY` in the `sealcomms_binding` column of the token row.
- An expired token (`expires_at` or `sanctum.expiration`), a revoked or deleted token, or a binding that cannot be decrypted all resolve to "no session", which answers `401 missing_key`.
- After rotating `APP_KEY`, users simply log in again.

### Other guards

For any other guard, implement `Sealcomms\Laravel\Contracts\SessionBinding` and set `session_binding` to your class (it is resolved from the container). The example below covers cookie sessions:

```php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Sealcomms\Laravel\Contracts\SessionBinding;
use Sealcomms\Session\ResolvedSession;

final class WebSessionBinding implements SessionBinding
{
    public function resolve(Request $request): ?ResolvedSession
    {
        if (!$request->hasSession() || !$request->user()) {
            return null;
        }
        try {
            $binding = base64_decode(Crypt::decryptString((string) $request->session()->get('sealcomms.binding')), true);
        } catch (\Throwable) {
            return null;                                       // undecryptable = absent
        }

        return strlen((string) $binding) === 32
            ? new ResolvedSession($request->session()->getId(), $binding, (string) $request->user()->getAuthIdentifier())
            : null;
    }

    public function attach(string $sessionId, string $binding): void
    {
        session()->put('sealcomms.binding', Crypt::encryptString(base64_encode($binding)));
    }

    public function detach(string $sessionId): void
    {
        session()->forget('sealcomms.binding');
    }

    public function sessionId(mixed $session): ?string
    {
        return session()->getId();
    }
}
```

The middleware runs after `StartSession` and before authentication. In the login action, call `$request->session()->regenerate()` before `Sealcomms::attach($request, null)`.

## Incidents

Every incident of SPEC 12 is dispatched as one typed event, `Sealcomms\Laravel\Events\IncidentOccurred`. The event exposes:

- `type` (`Sealcomms\Incident\IncidentType`);
- `severity` (`critical`, `high`, `medium` or `low`);
- `state` (`raise`/`clear` for state incidents, else `null`);
- `incident->verified`, `incident->code`, `incident->httpStatus`, `incident->context`;
- `toArray()`.

The context holds only `ip`, `method`, `path` (without query), `route`, `session_id`, `user_id`, `minute`, `reason` and `reported_code`. It never holds keys, tokens, nonces, payloads or decrypted content, so do not add any in your listeners.

| Type | Severity | Source |
| --- | --- | --- |
| `production_disable_attempt` | critical | `SEALCOMMS_ENABLED=false` in production |
| `misconfigured` | critical, state | configuration problems |
| `replay_store_unavailable` | critical, state | nonce store errors. Cleared on the next successful registration, or by `sealcomms:watch`. |
| `route_signature_invalid`, `route_signature_missing` | high | BFF signature wrong, or required but absent |
| `replayed`, `handshake_invalid`, `handshake_rate_limited`, `unsupported_response` | high | — |
| `client_response_invalid` | high | session reports (`/sealcomms/incidents`) |
| `handshake_signature`, `details_signature`, `downgrade_attempt` | high | pre-login reports (unverified, truncated IP) |
| `decrypt_failed`, `route_mismatch`, `file_invalid`, `plain_request` | medium | — |
| `window_expired`, `missing_key`, `segment_out_of_range` | low | — |

The default listener writes each event to the log. The channel is `SEALCOMMS_LOG_CHANNEL`, or the default channel. Critical events log at `critical`, high at `error`, medium at `warning`, low at `info`, and clears at `notice`. Disable it with `incidents.log => false`.

Nothing is stored and nobody is notified by default. To add that, register your own listener:

```php
// AppServiceProvider::boot()
Event::listen(IncidentOccurred::class, function (IncidentOccurred $e) {
    SealcommsIncident::create($e->toArray());                       // your own table
    if ($e->severity === \Sealcomms\Incident\Severity::Critical && $e->isRaise()) {
        Notification::route('mail', config('app.security_mail'))->notify(new SecurityAlert($e->toArray()));
    }
});
```

SPEC 12.3 recommends the following:

- aggregate incidents per type;
- alert on 1 critical or high incident, 10 medium or 50 low;
- leave 60 minutes of quiet between repeats of the same incident.

Notification of `replay_store_unavailable` must not depend on the nonce store. If it is Redis, do not queue it on that Redis.

## Artisan commands

| Command | What it does |
| --- | --- |
| `sealcomms:generate-keys [--transport] [--signing] [--next] [--bff=web,admin] [--write] [--force]` | Prints new keys for `.env`, plus key ids and the signing public key to pin. With no selection it prints the transport and signing keys. It writes `.env` only with `--write`, after confirmation (`--force` skips the confirmation). |
| `sealcomms:check [--no-probe]` | Runs the configured check of SPEC 4.5 and probes the nonce store. Prints key ids (never secrets) and checks the binding column. Exits non-zero on failure. |
| `sealcomms:watch [--interval=30] [--failures=2] [--iterations=0]` | Optional watchdog. Pings the nonce store and raises `replay_store_unavailable` after consecutive failures, then clears it on recovery. While disabled or misconfigured it idles instead of exiting. Run it under Supervisor. |

## FAQ

**Do I need Redis?**
In production you need a shared, persistent nonce store with eviction policy `noeviction`. Redis is the reference; any `redis`, `database`, `memcached` or `dynamodb` cache store counts as shared. Outside production you can set `SEALCOMMS_NONCE_STORE=array` (or `file`) with `SEALCOMMS_REQUIRE_SHARED_STORE=false`. Any store error fails closed with `503`.

**Can I turn it off locally?**
Yes. Set `SEALCOMMS_ENABLED=false` in a non-production environment. The state becomes `plain` and requests pass in clear. In production the flag is ignored and an incident is raised.

**Why does my client get `401 missing_key` instead of my 401 JSON?**
On protected routes, the middleware answers before the guard when no session or binding is found. Clients end the session on `missing_key`.

**My response is a 422 / 204 / redirect: does it still work?**
Yes. The wire status is always 200 and the real status is inside the sealed envelope. Clients read it from there.

**How do I keep a third-party webhook outside the mechanism?**
Add its route name or path glob to `excluded_routes`, on the server and in the client configuration.

**Is it compatible with Octane?**
Yes. The core services are stateless per request, and per-request data travels in the request objects.

**Large downloads?**
Each segment request reads only its slice, but generated content without an `ETag` is hashed once per segment to compute the stable etag. Send an `ETag` header, for example `md5_file` of a stored object, to avoid that cost.

**How do I rotate the signing key?**
Follow SPEC 13.6:

1. Set `SEALCOMMS_SIGNING_NEXT_KEY` (`generate-keys --next`) and ship clients that pin both public keys.
2. Promote the next key to `SEALCOMMS_SIGNING_KEY`, and set `SEALCOMMS_SIGNING_PREVIOUS_PUBLIC_KEY` to the old public key.
3. Remove the previous key later.

Sessions survive the rotation. Rotating the transport key ends every session.

## Development

```bash
composer install     # uses path repositories ../sealcomms-php and ../sealcomms-spec
composer test
```

The suite runs on Orchestra Testbench with Sanctum and SQLite in memory. It drives the application like a browser client: handshake, login and attach, sealed requests and responses, logout, replay, window, flags, misconfiguration, BFF signatures, uploads and downloads, normalization, rate limits and commands. It checks the endpoints against the `sealcomms-spec` vectors.

Notes for the core and the spec are in [CORE-FEEDBACK.md](CORE-FEEDBACK.md) and [SPEC-FEEDBACK.md](SPEC-FEEDBACK.md).

## License

MIT, see [LICENSE](LICENSE).
