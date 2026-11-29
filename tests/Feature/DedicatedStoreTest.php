<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Sealcomms\Laravel\SealcommsServiceProvider;
use Sealcomms\Laravel\Store\StoreIdentity;
use Sealcomms\Laravel\Tests\Support\FakePredis;
use Sealcomms\Laravel\Tests\TestCase;
use Sealcomms\Server\SealcommsServer;
use Sealcomms\Store\NonceStore;

/**
 * Default nonce store: the dedicated "sealcomms" Redis connection (SPEC 13.4, review M8).
 */
final class DedicatedStoreTest extends TestCase
{
    private FakePredis $redis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->redis = new FakePredis(fn (): int => $this->clock->now()->getTimestamp());
        $this->app->instance(SealcommsServiceProvider::REDIS_CLIENT, fn (string $connection): object => $this->redis);
        $this->reconfigure(['nonce_store' => 'redis', 'require_shared_store' => null]);
    }

    public function test_the_dedicated_connection_is_defined_with_its_own_database(): void
    {
        $this->assertSame('3', (string) config('database.redis.sealcomms.database'));
        $this->assertSame('redis://@127.0.0.1:6379/3', $this->app->make(NonceStore::class)->identity());
        $this->assertTrue($this->app->make(NonceStore::class)->isShared());
    }

    public function test_full_flow_on_the_redis_store(): void
    {
        $login = $this->login();
        $first = $this->sealed($login['token'], $login['binding'], 'POST', '/api/v1/notes', ['title' => 'x']);
        $this->assertSame(200, $this->open($login['binding'], $first['sealed'], $first['response'])['status']);

        $again = $this->sendSealed($first['sealed'], 'POST', '/api/v1/notes', ['authorization' => 'Bearer ' . $login['token']]);
        $this->assertSame('replayed', self::errorCode($again));
        $this->assertGreaterThan(0, $this->redis->commands);
    }

    public function test_production_refuses_a_store_shared_with_the_cache_session_or_queue(): void
    {
        $this->app['config']->set('database.redis.cache', ['host' => '127.0.0.1', 'port' => 6379, 'database' => '3']);
        $this->app['config']->set('cache.stores.redis', ['driver' => 'redis', 'connection' => 'cache']);
        $this->app['config']->set('cache.default', 'redis');
        $this->reconfigure([], 'production');

        $this->assertSame('misconfigured', $this->details()->json('sealcomms.state'));
        $this->assertContains('redis://@127.0.0.1:6379/3', $this->app->make(StoreIdentity::class)->hostStores());
    }

    public function test_session_and_queue_connections_count_as_host_stores(): void
    {
        $this->app['config']->set('session.driver', 'redis');
        $this->app['config']->set('session.connection', 'sealcomms');
        $this->assertContains('redis://@127.0.0.1:6379/3', $this->app->make(StoreIdentity::class)->hostStores());

        $this->app['config']->set('session.driver', 'file');
        $this->app['config']->set('queue.default', 'redis');
        $this->app['config']->set('queue.connections.redis', ['driver' => 'redis', 'connection' => 'sealcomms']);
        $this->assertContains('redis://@127.0.0.1:6379/3', $this->app->make(StoreIdentity::class)->hostStores());
    }

    public function test_production_requires_noeviction(): void
    {
        $this->redis->policy = 'allkeys-lru';
        $this->app['config']->set('cache.default', 'file');
        $this->reconfigure([], 'production');

        $this->assertSame('misconfigured', $this->details()->json('sealcomms.state'));
        $this->artisan('sealcomms:check')->expectsOutputToContain('maxmemory-policy is allkeys-lru')->assertFailed();

        $this->redis->policy = 'noeviction';
        $this->reconfigure([], 'production');
        $this->assertSame('secure', $this->details()->json('sealcomms.state'));
    }

    public function test_check_reports_eviction_outside_production(): void
    {
        $this->redis->policy = 'volatile-lru';
        Artisan::call('sealcomms:check');
        $output = Artisan::output();

        $this->assertStringContainsString('[WARN] nonce_store_eviction: maxmemory-policy is volatile-lru', $output);
        $this->assertStringContainsString('[OK] nonce_store_dedicated', $output);
    }

    public function test_an_unreachable_redis_fails_closed_with_503(): void
    {
        $login = $this->login();
        $this->redis->down = true;

        $result = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/notes');
        $result['response']->assertStatus(503);
        $this->assertSame('replay_store_unavailable', self::errorCode($result['response']));
        $this->send('POST', '/api/sealcomms/handshake')->assertStatus(503);
    }

    public function test_a_connection_failure_at_creation_is_a_store_error_not_misconfigured(): void
    {
        $this->app->instance(SealcommsServiceProvider::REDIS_CLIENT, static fn (string $c): object => throw new \RuntimeException('Connection refused'));
        $this->reconfigure([]);

        $this->assertSame('secure', $this->details()->json('sealcomms.state'));
        $this->assertSame('replay_store_unavailable', self::errorCode($this->send('POST', '/api/sealcomms/handshake')));
    }

    public function test_state_incidents_are_raised_once_and_cleared_once_across_requests(): void
    {
        $login = $this->login();
        $this->redis->down = true;
        for ($i = 0; $i < 3; $i++) {
            $this->freshProcess();
            $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/notes');
        }
        $this->redis->down = false;
        for ($i = 0; $i < 2; $i++) {
            $this->freshProcess();
            $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/notes');
        }

        $states = array_map(
            static fn ($e): string => $e->state->value,
            array_values(array_filter($this->incidents, static fn ($e): bool => $e->type->value === 'replay_store_unavailable')),
        );
        $this->assertSame(['raise', 'clear'], $states);
    }

    /**
     * Simulates PHP-FPM: every request builds the server again; the incident state lives on disk.
     */
    private function freshProcess(): void
    {
        $this->app->forgetInstance(SealcommsServer::class);
        $this->app->forgetInstance(\Sealcomms\Http\SealcommsMiddleware::class);
        $this->app->forgetInstance(NonceStore::class);
        $this->app->forgetInstance(\Sealcomms\Incident\IncidentStateStore::class);
        SealcommsServer::resetProcessState();
    }
}
