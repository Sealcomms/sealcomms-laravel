<?php

use Sealcomms\Keys\KeyGenerator;
use Sealcomms\Laravel\Session\SanctumSessionBinding;

$bffClients = array_values(array_filter(array_map('trim', explode(',', (string) env('SEALCOMMS_BFF_CLIENTS', '')))));

return [

    /*
    |--------------------------------------------------------------------------
    | Enabled flag and environment (SPEC 4.4)
    |--------------------------------------------------------------------------
    |
    | Absent, empty or any unparseable value keeps encryption ON. Only an explicit
    | false / 0 / off / no turns it off, and only outside production. In production a
    | false value is ignored and raises the "production_disable_attempt" incident.
    |
    | "environment" null = APP_ENV. Every environment name except exactly "local",
    | "testing" or "development" is production (an empty name too), whatever
    | app()->isProduction() says.
    |
    */

    'enabled' => env('SEALCOMMS_ENABLED'),

    'environment' => null,

    /*
    |--------------------------------------------------------------------------
    | Keys (SPEC 4.1) - generate with: php artisan sealcomms:generate-keys
    |--------------------------------------------------------------------------
    */

    'transport_key' => env('SEALCOMMS_TRANSPORT_KEY'),
    'signing_key' => env('SEALCOMMS_SIGNING_KEY'),
    'signing_next_key' => env('SEALCOMMS_SIGNING_NEXT_KEY'),
    'signing_previous_public_key' => env('SEALCOMMS_SIGNING_PREVIOUS_PUBLIC_KEY'),

    /*
    |--------------------------------------------------------------------------
    | BFF clients (SPEC 4.2, 7.3, 7.3.1)
    |--------------------------------------------------------------------------
    |
    | SEALCOMMS_BFF_CLIENTS=web,admin with one SEALCOMMS_BFF_SECRET_<ID> per client
    | (upper-cased, "-" replaced by "_"); generate with sealcomms:generate-keys --bff=web.
    |
    | "bff_routes" lists, per client, the browser route -> API route pairs the BFF may
    | sign. "api" patterns are full request paths (mount path included). A {name}
    | placeholder must capture the same segment on both sides. Required for every client
    | in production (a pair outside the list is 403 route_not_allowed); outside
    | production a client without an entry may use every route, with a warning.
    |
    |   'web' => [
    |       ['browser' => 'GET /bff/notes', 'api' => 'GET /api/v1/notes'],
    |       ['browser' => 'PUT /bff/notes/{id}', 'api' => 'PUT /api/v1/notes/{id}'],
    |   ],
    |
    */

    'bff_clients' => array_map(
        static fn (string $id): array => [$id, env(KeyGenerator::bffSecretVariable($id))],
        $bffClients,
    ),

    'bff_routes' => [],

    'require_route_signature' => env('SEALCOMMS_REQUIRE_ROUTE_SIGNATURE'),

    /*
    |--------------------------------------------------------------------------
    | Nonce store (SPEC 4.5, 13.4)
    |--------------------------------------------------------------------------
    |
    | "redis" (default) uses the dedicated Redis connection named below, with atomic
    | SET NX EX / GET+DEL scripts. Define it in config/database.php (see README); when it
    | is missing it is created from SEALCOMMS_REDIS_* / REDIS_* with database index 3.
    | It must not be the connection of the cache, session or queue store, and in
    | production its maxmemory-policy must be noeviction (both make the state
    | misconfigured otherwise).
    |
    | Any other value is the name of a store of config/cache.php (for development, or
    | "database" without Redis). "nonce_store_shared" overrides the shared detection
    | (redis, database, memcached and dynamodb count as shared).
    |
    */

    'nonce_store' => env('SEALCOMMS_NONCE_STORE', 'redis'),
    'redis_connection' => env('SEALCOMMS_REDIS_CONNECTION', 'sealcomms'),
    'redis' => [
        'url' => env('SEALCOMMS_REDIS_URL'),
        'host' => env('SEALCOMMS_REDIS_HOST', env('REDIS_HOST', '127.0.0.1')),
        'username' => env('SEALCOMMS_REDIS_USERNAME', env('REDIS_USERNAME')),
        'password' => env('SEALCOMMS_REDIS_PASSWORD', env('REDIS_PASSWORD')),
        'port' => env('SEALCOMMS_REDIS_PORT', env('REDIS_PORT', '6379')),
        'database' => env('SEALCOMMS_REDIS_DB', '3'),
    ],
    'nonce_store_shared' => null,
    'require_shared_store' => env('SEALCOMMS_REQUIRE_SHARED_STORE'),

    // Extra identities the nonce store must differ from; the cache, session and queue stores are added automatically.
    'host_store_identities' => [],

    // Cache store for the handshake and report rate limits; null uses the nonce store.
    'rate_limit_store' => null,

    /*
    |--------------------------------------------------------------------------
    | Numeric parameters (out of range values make the state misconfigured)
    |--------------------------------------------------------------------------
    */

    'handshake_ttl' => env('SEALCOMMS_HANDSHAKE_TTL'),                         // 120, 30..300
    'handshake_per_minute' => env('SEALCOMMS_HANDSHAKE_PER_MINUTE'),           // 5, >= 1
    'handshake_max_outstanding' => env('SEALCOMMS_HANDSHAKE_MAX_OUTSTANDING'), // 10000, >= 100
    // Share of the cap per address prefix in percent; null = core defaults "v4/32=2,v4/24=10,v6/64=2,v6/56=10,v6/48=10".
    'handshake_prefix_shares' => env('SEALCOMMS_HANDSHAKE_PREFIX_SHARES'),
    'replay_ttl' => env('SEALCOMMS_REPLAY_TTL'),                               // 240, >= 240
    'segment_mib' => env('SEALCOMMS_SEGMENT_MIB'),                             // 4, 1..16
    'parallel_segments' => env('SEALCOMMS_PARALLEL_SEGMENTS'),                 // 2, 1..8
    'prelogin_reports_per_minute' => env('SEALCOMMS_PRELOGIN_REPORTS_PER_MINUTE'), // 5
    'session_reports_per_minute' => env('SEALCOMMS_SESSION_REPORTS_PER_MINUTE'),   // 6
    'skew_probe_minutes' => env('SEALCOMMS_SKEW_PROBE_MINUTES'),               // 10, 0..60

    /*
    |--------------------------------------------------------------------------
    | Trusted proxies (SPEC 13.3)
    |--------------------------------------------------------------------------
    |
    | Comma-separated IPs/CIDRs of the front proxy and the BFF, allowed to set
    | x-forwarded-* for the audience, the client IP and the rate keys. Empty trusts
    | nobody. Sealcomms applies this list itself, independently of Laravel.
    |
    | "trusted_proxies_apply_to_laravel" (off by default) also hands the list to
    | Laravel's TrustProxies, trusting only X-Forwarded-For and X-Forwarded-Proto.
    | "trusted_proxies_trust_host" adds X-Forwarded-Host/Port: enable it only together
    | with Laravel's TrustHosts middleware (and a correct APP_URL), see README.
    |
    */

    'trusted_proxies' => env('SEALCOMMS_TRUSTED_PROXIES', ''),
    'trusted_proxies_apply_to_laravel' => false,
    'trusted_proxies_trust_host' => false,

    /*
    |--------------------------------------------------------------------------
    | Paths and routes (SPEC 4.1, 4.6)
    |--------------------------------------------------------------------------
    |
    | "api_mount" is the API mount point, the prefix of the API routes (routes/api.php
    | uses /api). SPEC 4.7: excluded_routes, handshake_routes and published_exclusions
    | are written relative to it (e.g. "/public/hook" for /api/public/hook), the client
    | writes its lists relative to the path of its apiBase, and a path outside the mount
    | matches no list. The endpoints are registered and recognised only under it.
    | SEALCOMMS_MOUNT_PATH / "mount_path" are deprecated aliases.
    |
    | Route patterns: a pattern starting with "/" matches only request paths (relative
    | to api_mount); any other pattern matches only Laravel route names. "*" matches one
    | non-empty segment, "**" zero or more segments, "{name}" one captured segment. An
    | invalid pattern makes the state misconfigured. Clients match paths only, so use
    | path patterns in handshake_routes and excluded_routes and copy them to the client.
    |
    */

    // null = the deprecated "mount_path" of an older published config, else "/api".
    'api_mount' => env('SEALCOMMS_API_MOUNT', env('SEALCOMMS_MOUNT_PATH')),

    'endpoints' => [
        'details' => '/sealcomms/details',
        'handshake' => '/sealcomms/handshake',
        'client_incidents' => '/sealcomms/client-incidents',
        'incidents' => '/sealcomms/incidents',
    ],

    // Middleware group the sealcomms and sealcomms.confirm middleware are added to (first and last), so the
    // group's own responses (CSRF 419, throttle 429, ...) are sealed too. null = only Route::sealcomms().
    'middleware_group' => 'api',

    'routes' => [
        // Register the four endpoint routes.
        'register' => true,
        // Extra middleware for the endpoint routes (the "sealcomms" middleware is always added).
        'middleware' => [],
    ],

    // Login and other unauthenticated actions whose input must be sealed, e.g. ['/v1/auth/login'].
    'handshake_routes' => [],

    // Routes outside the mechanism (e.g. third-party callbacks), e.g. ['/v1/webhooks/**'].
    'excluded_routes' => [],

    // Path patterns clients may send in plain, relative to api_mount; signed in the details statement.
    // Each one must be covered by excluded_routes (misconfigured otherwise).
    'published_exclusions' => [],

    // Host response headers moved into the sealed envelope (set-cookie and hop-by-hop headers are refused).
    'response_headers' => ['location', 'content-disposition', 'content-language', 'retry-after', 'x-total-count'],

    // Add "server_time" to the sealed 2xx object answer of a handshake route (login, SPEC 7.7).
    'handshake_server_time' => true,

    // Never altered by input normalization (any nesting depth).
    'password_fields' => ['password', 'password_confirmation', 'current_password', 'new_password'],

    /*
    |--------------------------------------------------------------------------
    | Input normalization (SPEC 7.6)
    |--------------------------------------------------------------------------
    |
    | Middleware re-run over the decrypted input. null = the TrimStrings and
    | ConvertEmptyStringsToNull middleware (or subclasses) of the global HTTP
    | middleware, in their order; their except lists and skip callbacks apply.
    |
    */

    'normalizers' => null,

    /*
    |--------------------------------------------------------------------------
    | Session binding (SPEC 7.7)
    |--------------------------------------------------------------------------
    |
    | Class implementing Sealcomms\Laravel\Contracts\SessionBinding. The default stores
    | the binding and the BFF client encrypted (APP_KEY) in columns of the Sanctum
    | personal access token, and confirms after authentication that the request was
    | authenticated by that same token.
    |
    */

    'session_binding' => SanctumSessionBinding::class,

    'sanctum' => [
        'column' => 'sealcomms_binding',
        'bff_client_column' => 'sealcomms_bff_client',
    ],

    /*
    |--------------------------------------------------------------------------
    | Incidents (SPEC 12)
    |--------------------------------------------------------------------------
    |
    | Every incident is dispatched as Sealcomms\Laravel\Events\IncidentOccurred.
    | The default listener writes it to the log channel below (null = default).
    |
    | "incident_state_dir" holds the open state of state incidents, shared by every
    | worker of the host and independent of Redis (null = storage/framework/sealcomms/
    | incidents, created with mode 0700). It must belong to the PHP process user with
    | mode 0700. A wider mode on a directory owned by the process user (e.g. after
    | "chmod -R 775 storage") is reset to 0700 and logged once. "incident_state_trust_owner"
    | is honoured only when ext-posix is missing, so the owner cannot be checked.
    |
    */

    'incidents' => [
        'log' => true,
        'log_channel' => env('SEALCOMMS_LOG_CHANNEL'),
    ],

    'incident_state_dir' => env('SEALCOMMS_INCIDENT_STATE_DIR'),
    'incident_state_trust_owner' => env('SEALCOMMS_INCIDENT_STATE_TRUST_OWNER'),

    /*
    |--------------------------------------------------------------------------
    | Temporary files
    |--------------------------------------------------------------------------
    |
    | Decrypted uploads go to this directory (mode 0700, null = storage/app/sealcomms-tmp).
    | They are deleted when the request ends, at shutdown after a crash, and by the
    | hourly sealcomms:prune-temp schedule (files older than prune_minutes).
    |
    */

    'temp_dir' => null,
    'temp_prune_minutes' => 60,
    'schedule_prune' => true,

    // sealcomms:watch defaults.
    'watch' => [
        'interval' => 30,
        'failures' => 2,
    ],

];
