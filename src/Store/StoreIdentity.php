<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Store;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\ConfigurationUrlParser;

/**
 * Connection identities of Laravel stores, for the nonce store dedication check (SPEC 4.5, 13.4).
 *
 * Redis connections are identified by user, host, port and database index; database-backed
 * stores by connection name and table; other drivers by driver and store name.
 */
final class StoreIdentity
{
    public function __construct(private readonly Repository $config)
    {
    }

    public function redis(string $connection): string
    {
        $settings = $this->config->get('database.redis.' . $connection);
        if (!is_array($settings)) {
            return 'redis:undefined:' . $connection;
        }
        if (isset($settings['url']) && is_string($settings['url']) && $settings['url'] !== '') {
            $settings = array_merge($settings, (new ConfigurationUrlParser())->parseConfiguration($settings));
        }
        $host = (string) ($settings['host'] ?? '127.0.0.1');
        $port = (string) ($settings['port'] ?? (str_starts_with($host, '/') ? '' : '6379'));

        return sprintf(
            'redis://%s@%s:%s/%s',
            (string) ($settings['username'] ?? ''),
            strtolower($host),
            $port,
            (string) ($settings['database'] ?? '0'),
        );
    }

    public function cacheStore(?string $name): ?string
    {
        if ($name === null || $name === '') {
            return null;
        }
        $store = $this->config->get('cache.stores.' . $name);
        if (!is_array($store)) {
            return null;
        }

        return match ($store['driver'] ?? null) {
            'redis' => $this->redis((string) ($store['connection'] ?? 'default')),
            'database' => 'database://' . ($store['connection'] ?? $this->config->get('database.default')) . '/' . ($store['table'] ?? 'cache'),
            default => ($store['driver'] ?? 'unknown') . '://' . $name,
        };
    }

    /**
     * Identities of the application's default cache store, session store and default queue connection.
     *
     * @return list<string>
     */
    public function hostStores(): array
    {
        $out = [];
        $out[] = $this->cacheStore((string) $this->config->get('cache.default'));
        $out[] = $this->sessionStore();
        $out[] = $this->queueStore();

        return array_values(array_unique(array_filter($out, static fn (?string $v): bool => $v !== null)));
    }

    private function sessionStore(): ?string
    {
        $driver = $this->config->get('session.driver');

        return match ($driver) {
            'redis' => $this->redis((string) ($this->config->get('session.connection') ?? 'default')),
            'database' => 'database://' . ($this->config->get('session.connection') ?? $this->config->get('database.default')) . '/' . ($this->config->get('session.table') ?? 'sessions'),
            'memcached', 'dynamodb', 'apc' => $this->cacheStore((string) ($this->config->get('session.store') ?? $driver)),
            default => null,
        };
    }

    private function queueStore(): ?string
    {
        $name = $this->config->get('queue.default');
        $connection = is_string($name) ? $this->config->get('queue.connections.' . $name) : null;
        if (!is_array($connection)) {
            return null;
        }

        return match ($connection['driver'] ?? null) {
            'redis' => $this->redis((string) ($connection['connection'] ?? 'default')),
            'database' => 'database://' . ($connection['connection'] ?? $this->config->get('database.default')) . '/' . ($connection['table'] ?? 'jobs'),
            default => null,
        };
    }
}
