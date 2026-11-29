<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Sealcomms\Laravel\Store\CacheNonceStore;
use Sealcomms\Laravel\Tests\TestCase;
use Sealcomms\Store\NonceStore;
use Sealcomms\Store\NonceStoreException;

final class CacheNonceStoreTest extends TestCase
{
    public function test_add_put_and_single_take(): void
    {
        $store = new CacheNonceStore(new Repository(new ArrayStore()), true, 'array://test');

        $this->assertTrue($store->add('n', 180));
        $this->assertFalse($store->add('n', 180));
        $store->put('h', 'secret', 120);
        $this->assertSame('secret', $store->take('h'));
        $this->assertNull($store->take('h'));
        $this->assertNull($store->take('absent'));
        $this->assertTrue($store->isShared());
    }

    public function test_take_is_claimed_once_even_if_the_value_is_still_readable(): void
    {
        $cache = new Repository(new ArrayStore());
        $store = new CacheNonceStore($cache, true, 'array://test');
        $store->put('h', 'secret', 120);
        $cache->add('h:taken', 1, 60);

        $this->assertNull($store->take('h'));
    }

    public function test_failures_surface_as_store_exceptions(): void
    {
        $broken = $this->createMock(\Illuminate\Contracts\Cache\Repository::class);
        $broken->method('add')->willThrowException(new \RuntimeException('connection refused'));
        $broken->method('get')->willThrowException(new \RuntimeException('connection refused'));
        $broken->method('put')->willThrowException(new \RuntimeException('connection refused'));
        $store = new CacheNonceStore($broken, true, 'broken://test');

        foreach ([fn () => $store->add('k', 1), fn () => $store->put('k', 'v', 1), fn () => $store->take('k')] as $call) {
            try {
                $call();
                $this->fail('expected NonceStoreException');
            } catch (NonceStoreException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_shared_detection_from_the_cache_driver(): void
    {
        $this->assertFalse($this->app->make(NonceStore::class)->isShared());

        $this->app['config']->set('cache.stores.db', ['driver' => 'database', 'table' => 'cache', 'connection' => null]);
        $this->reconfigure(['nonce_store' => 'db']);
        $this->assertTrue($this->app->make(NonceStore::class)->isShared());

        $this->reconfigure(['nonce_store' => 'array', 'nonce_store_shared' => true]);
        $this->assertTrue($this->app->make(NonceStore::class)->isShared());
    }

    public function test_a_failing_store_fails_closed_with_503(): void
    {
        $login = $this->login();
        $broken = $this->createMock(\Illuminate\Contracts\Cache\Repository::class);
        $broken->method('add')->willThrowException(new \RuntimeException('down'));
        $this->reconfigure([]);
        $this->app->instance(NonceStore::class, new CacheNonceStore($broken, true, 'broken://test'));

        $result = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/notes');
        $result['response']->assertStatus(503);
        $this->assertSame('replay_store_unavailable', self::errorCode($result['response']));
        $event = $this->incident('replay_store_unavailable');
        $this->assertTrue($event->isRaise());
    }
}
