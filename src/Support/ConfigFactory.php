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
        'bff_clients', 'require_route_signature', 'nonce_store', 'require_shared_store',
        'handshake_ttl', 'handshake_per_minute', 'replay_ttl', 'segment_mib', 'parallel_segments',
        'prelogin_reports_per_minute', 'session_reports_per_minute', 'skew_probe_minutes',
        'trusted_proxies', 'endpoints', 'mount_path', 'handshake_routes', 'excluded_routes', 'password_fields',
        'handshake_server_time',
    ];

    /**
     * @param array<string, mixed> $settings
     */
    public static function make(array $settings, bool $production): Config
    {
        $values = [];
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $settings) && $settings[$key] !== null) {
                $values[$key] = $settings[$key];
            }
        }
        // config('...') keeps env() conversions: "false" arrives as boolean false, which is still an explicit false.
        if (isset($values['mount_path']) && is_string($values['mount_path'])) {
            $mount = '/' . trim($values['mount_path'], '/');
            $values['mount_path'] = $mount === '/' ? '' : $mount;
        }

        return Config::fromArray($values, $production);
    }

    /**
     * @param list<string> $environments
     */
    public static function isProduction(string $environment, array $environments): bool
    {
        return in_array($environment, $environments, true);
    }
}
