<?php

use Sealcomms\Keys\KeyGenerator;
use Sealcomms\Laravel\Session\SanctumSessionBinding;

$bffClients = array_values(array_filter(array_map('trim', explode(',', (string) env('SEALCOMMS_BFF_CLIENTS', '')))));

return [

    /*
    |--------------------------------------------------------------------------
    | Enabled flag (SPEC 4.4)
    |--------------------------------------------------------------------------
    |
    | Absent, empty or any unparseable value keeps encryption ON. Only an explicit
    | false / 0 / off / no turns it off, and only outside production. In production a
    | false value is ignored and raises the "production_disable_attempt" incident.
    |
    */

    'enabled' => env('SEALCOMMS_ENABLED'),

    // Application environments treated as production (APP_ENV).
    'production_environments' => ['production'],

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
    | BFF clients
    |--------------------------------------------------------------------------
    |
    | SEALCOMMS_BFF_CLIENTS=web,admin with one SEALCOMMS_BFF_SECRET_<ID> per client
    | (upper-cased, "-" replaced by "_"). Stored as a list of [id, secret] pairs.
    |
    */

    'bff_clients' => array_map(
        static fn (string $id): array => [$id, env(KeyGenerator::bffSecretVariable($id))],
        $bffClients,
    ),

    'require_route_signature' => env('SEALCOMMS_REQUIRE_ROUTE_SIGNATURE'),

    /*
    |--------------------------------------------------------------------------
    | Nonce store (SPEC 13.4)
    |--------------------------------------------------------------------------
    |
    | Name of a store of config/cache.php. It must be shared by every API instance
    | (Redis with persistence and "noeviction"). Any store error fails closed with
    | 503 replay_store_unavailable. "nonce_store_shared" overrides the detection
    | (redis, database, memcached and dynamodb drivers count as shared).
    |
    */

    'nonce_store' => env('SEALCOMMS_NONCE_STORE', 'redis'),
    'nonce_store_shared' => null,
    'require_shared_store' => env('SEALCOMMS_REQUIRE_SHARED_STORE'),

    // Cache store for the handshake and report rate limits; null uses the nonce store.
    'rate_limit_store' => null,

    /*
    |--------------------------------------------------------------------------
    | Numeric parameters (out of range values make the state misconfigured)
    |--------------------------------------------------------------------------
    */

    'handshake_ttl' => env('SEALCOMMS_HANDSHAKE_TTL'),
    'handshake_per_minute' => env('SEALCOMMS_HANDSHAKE_PER_MINUTE'),
    'replay_ttl' => env('SEALCOMMS_REPLAY_TTL'),
    'segment_mib' => env('SEALCOMMS_SEGMENT_MIB'),
    'parallel_segments' => env('SEALCOMMS_PARALLEL_SEGMENTS'),
    'prelogin_reports_per_minute' => env('SEALCOMMS_PRELOGIN_REPORTS_PER_MINUTE'),
    'session_reports_per_minute' => env('SEALCOMMS_SESSION_REPORTS_PER_MINUTE'),
    'skew_probe_minutes' => env('SEALCOMMS_SKEW_PROBE_MINUTES'),

    /*
    |--------------------------------------------------------------------------
    | Trusted proxies (SPEC 13.3)
    |--------------------------------------------------------------------------
    |
    | Comma-separated IPs/CIDRs allowed to set x-forwarded-* for the audience and the
    | client IP. Empty trusts nobody. Independent of Laravel's TrustProxies; set
    | "apply_to_laravel" to true to also hand the same list to TrustProxies.
    |
    */

    'trusted_proxies' => env('SEALCOMMS_TRUSTED_PROXIES', ''),
    'trusted_proxies_apply_to_laravel' => false,

    /*
    |--------------------------------------------------------------------------
    | Paths and routes
    |--------------------------------------------------------------------------
    |
    | "mount_path" is the API mount point: it is removed from request paths before
    | endpoints and route patterns are matched (the client's apiBase path). Endpoint
    | routes are registered at mount_path + endpoint.
    |
    | Route patterns use "*" as wildcard. A pattern starting with "/" is a path glob
    | relative to mount_path; any other pattern matches a route name. Both lists must
    | be identical on the client.
    |
    */

    'mount_path' => env('SEALCOMMS_MOUNT_PATH', '/api'),

    'endpoints' => [
        'details' => '/sealcomms/details',
        'handshake' => '/sealcomms/handshake',
        'client_incidents' => '/sealcomms/client-incidents',
        'incidents' => '/sealcomms/incidents',
    ],

    'routes' => [
        // Register the four endpoint routes.
        'register' => true,
        // Extra middleware for the endpoint routes (the "sealcomms" middleware is always added).
        'middleware' => [],
    ],

    // Login and other unauthenticated actions whose input must be sealed.
    'handshake_routes' => [],

    // Routes outside the mechanism (e.g. third-party callbacks).
    'excluded_routes' => [],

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
    | the binding encrypted (APP_KEY) in a column of the Sanctum personal access token.
    |
    */

    'session_binding' => SanctumSessionBinding::class,

    'sanctum' => [
        'column' => 'sealcomms_binding',
    ],

    /*
    |--------------------------------------------------------------------------
    | Incidents (SPEC 12)
    |--------------------------------------------------------------------------
    |
    | Every incident is dispatched as Sealcomms\Laravel\Events\IncidentOccurred.
    | The default listener writes it to the log channel below (null = default).
    |
    */

    'incidents' => [
        'log' => true,
        'log_channel' => env('SEALCOMMS_LOG_CHANNEL'),
    ],

    // Directory for decrypted uploads (deleted when the request ends); null = system temp dir.
    'temp_dir' => null,

    // sealcomms:watch defaults.
    'watch' => [
        'interval' => 30,
        'failures' => 2,
    ],

];
