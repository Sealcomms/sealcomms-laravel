<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Support;

use Sealcomms\Config\Config;

/**
 * Builds the core configuration from config/sealcomms.php.
 */
final class ConfigFactory
{
    private const KEYS = [
        'enabled', 'transport_key', 'signing_key', 'signing_next_key', 'signing_previous_public_key',
        'bff_clients', 'bff_routes', 'require_route_signature', 'nonce_store', 'require_shared_store',
        'handshake_ttl', 'handshake_per_minute', 'handshake_max_outstanding', 'handshake_prefix_shares', 'replay_ttl', 'segment_mib',
        'parallel_segments', 'prelogin_reports_per_minute', 'session_reports_per_minute', 'skew_probe_minutes',
        'trusted_proxies', 'endpoints', 'mount_path', 'handshake_routes', 'excluded_routes', 'published_exclusions',
        'response_headers', 'password_fields', 'handshake_server_time', 'host_store_identities',
        'incident_state_dir', 'incident_state_trust_owner',
    ];

    /**
     * @param array<string, mixed> $settings
     * @param string $appEnvironment APP_ENV, used when "environment" is null
     * @param list<string> $hostStoreIdentities identities of the cache, session and queue stores
     */
    public static function make(array $settings, string $appEnvironment, array $hostStoreIdentities = []): Config
    {
        $values = [];
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $settings) && $settings[$key] !== null) {
                $values[$key] = $settings[$key];
            }
        }
        // config() keeps env() conversions: "false" arrives as boolean false, which is still an explicit false.
        if (isset($values['mount_path']) && is_string($values['mount_path'])) {
            $mount = '/' . trim($values['mount_path'], '/');
            $values['mount_path'] = $mount === '/' ? '' : $mount;
        }
        $values['host_store_identities'] = array_values(array_unique(array_merge(
            array_map('strval', (array) ($values['host_store_identities'] ?? [])),
            $hostStoreIdentities,
        )));
        $legacy = $settings['incidents']['state_path'] ?? null;
        if (!isset($values['incident_state_dir']) && is_string($legacy) && $legacy !== '') {
            $values['incident_state_dir'] = $legacy;
        }
        $environment = $settings['environment'] ?? null;
        $values['environment'] = is_string($environment) ? $environment : $appEnvironment;

        return Config::fromArray($values, null);
    }
}
