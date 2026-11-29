<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Predis\Client as PredisClient;
use Sealcomms\Laravel\Tests\TestCase;
use Sealcomms\Store\NonceStore;

/**
 * The dedicated "sealcomms" connection against a real Redis, with Laravel's default connection prefix.
 * Uses SEALCOMMS_TEST_REDIS_HOST/PORT (default 127.0.0.1:16380, database 14); skipped when unreachable.
 */
final class RedisIntegrationTest extends TestCase
{
    private const PREFIX = 'laravel_database_';

    private PredisClient $raw;

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function clients(): iterable
    {
        yield 'phpredis' => ['phpredis'];
        yield 'predis' => ['predis'];
    }

    private function useRedis(string $client): void
    {
        $host = (string) (getenv('SEALCOMMS_TEST_REDIS_HOST') ?: '127.0.0.1');
        $port = (int) (getenv('SEALCOMMS_TEST_REDIS_PORT') ?: 16380);
        if ($client === 'phpredis' && !extension_loaded('redis')) {
            $this->markTestSkipped('ext-redis is not loaded');
        }
        $socket = @fsockopen($host, $port, $errno, $error, 1.0);
        if ($socket === false) {
            $this->markTestSkipped('no Redis server at ' . $host . ':' . $port);
        }
        fclose($socket);
        $this->raw = new PredisClient(['host' => $host, 'port' => $port, 'database' => 14]);
        $this->raw->flushdb();

        $config = $this->app['config'];
        $config->set('database.redis.client', $client);
        $config->set('database.redis.options.prefix', self::PREFIX);
        $config->set('database.redis.sealcomms', ['host' => $host, 'port' => $port, 'database' => 14]);
        $this->app->forgetInstance('redis');
        $this->app->forgetInstance('redis.connection');
        $this->reconfigure(['nonce_store' => 'redis', 'require_shared_store' => null]);
    }

    protected function tearDown(): void
    {
        if (isset($this->raw)) {
            $this->raw->flushdb();
        }
        parent::tearDown();
    }

    /**
     * @return list<string>
     */
    private function keys(string $pattern): array
    {
        return array_values(array_map('strval', $this->raw->keys($pattern)));
    }

    #[DataProvider('clients')]
    public function test_handshake_nonces_and_counters_share_one_prefixed_keyspace(string $client): void
    {
        $this->useRedis($client);

        $handshake = $this->handshake();
        $this->assertNotEmpty($handshake['id']);
        $this->assertCount(1, $this->keys(self::PREFIX . 'sealcomms:handshake:*[0-9a-f]'));
        $this->assertNotEmpty($this->keys(self::PREFIX . 'sealcomms:rate:*'), 'rate counters');

        $login = $this->login();
        $this->assertNotNull($login['token'], (string) $login['response']->getContent());
        // login() issued and consumed a second handshake: only the first, unused one is left.
        $this->assertCount(1, $this->keys(self::PREFIX . 'sealcomms:handshake:*[0-9a-f]'), 'the consumed handshake is taken');

        $first = $this->sealed($login['token'], $login['binding'], 'POST', '/api/v1/notes', ['title' => 'x']);
        $this->assertSame(200, $this->open($login['binding'], $first['sealed'], $first['response'])['status']);
        $this->assertNotEmpty($this->keys(self::PREFIX . 'sealcomms:nonce:*'));
        $again = $this->sendSealed($first['sealed'], 'POST', '/api/v1/notes', ['authorization' => 'Bearer ' . $login['token']]);
        $this->assertSame('replayed', self::errorCode($again));

        $this->assertSame([], $this->keys(self::PREFIX . self::PREFIX . '*'), 'no double prefix');
        $this->assertSame([], array_values(array_filter($this->keys('*'), static fn (string $k): bool => !str_starts_with($k, self::PREFIX))));

        $store = $this->app->make(NonceStore::class);
        $this->assertSame(3, $store->increment('sealcomms:it:n', 3, 30));
        $this->assertSame('3', (string) $this->raw->get(self::PREFIX . 'sealcomms:it:n'));
        $this->assertSame('noeviction', $store->evictionPolicy());
    }

    #[DataProvider('clients')]
    public function test_check_reports_dedication_and_eviction(string $client): void
    {
        $this->useRedis($client);

        Artisan::call('sealcomms:check');
        $output = Artisan::output();
        $this->assertStringContainsString('[OK] nonce_store_dedicated: dedicated (redis://@127.0.0.1:16380/14)', $output);
        $this->assertStringContainsString('[OK] nonce_store_eviction: noeviction', $output);
        $this->assertStringContainsString('sealcomms state: secure', $output);

        $this->app['config']->set('database.redis.cache', $this->app['config']->get('database.redis.sealcomms'));
        $this->app['config']->set('cache.stores.redis', ['driver' => 'redis', 'connection' => 'cache']);
        $this->app['config']->set('cache.default', 'redis');
        $this->reconfigure([], 'production');
        $this->artisan('sealcomms:check')
            ->expectsOutputToContain('shares its connection with the cache, session or queue store')
            ->assertFailed();
    }
}
