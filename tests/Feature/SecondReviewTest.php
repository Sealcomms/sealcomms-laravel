<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Sealcomms\Laravel\SealcommsServiceProvider;
use Sealcomms\Laravel\Tests\Support\FakePredis;
use Sealcomms\Laravel\Tests\Support\TestRoutes;
use Sealcomms\Laravel\Tests\Support\User;
use Sealcomms\Laravel\Tests\TestCase;
use Sealcomms\Store\NonceStore;

/**
 * Laravel items of the spec 1.4 security review (N3, N4, N9, limits, coverage, etags).
 */
final class SecondReviewTest extends TestCase
{
    public function test_n4_a_session_route_without_the_confirm_step_is_refused_before_the_action(): void
    {
        $login = $this->login();
        $result = $this->sealed($login['token'], $login['binding'], 'POST', '/api/v1/unconfirmed/counter', ['x' => 1]);

        $result['response']->assertStatus(401);
        $this->assertSame('missing_key', self::errorCode($result['response']));
        $this->assertSame(0, TestRoutes::$actions);
    }

    public function test_n4_a_cookie_session_is_refused_even_with_the_users_own_token(): void
    {
        $login = $this->login();
        $this->keepGuards = true;
        $this->actingAs(User::query()->firstOrFail(), 'web');
        $result = $this->sealed($login['token'], $login['binding'], 'POST', '/api/v1/counter', ['x' => 1]);

        $this->assertSame('missing_key', self::errorCode($result['response']));
        $this->assertSame(0, TestRoutes::$actions);
    }

    public function test_n4_check_lists_routes_without_the_confirm_step(): void
    {
        Artisan::call('sealcomms:check');
        $output = Artisan::output();
        $this->assertStringContainsString('[WARN] confirm_step: 1 sealed route(s) without sealcomms.confirm', $output);
        $this->assertStringContainsString('POST /api/v1/unconfirmed/counter', $output);

        $this->production();
        $this->artisan('sealcomms:check')->expectsOutputToContain('/api/v1/unconfirmed/counter')->assertFailed();
    }

    public function test_over_long_paths_are_414_even_without_a_route(): void
    {
        $long = '/api/' . implode('/', array_fill(0, 70, 'a'));
        $response = $this->send('GET', $long);
        $response->assertStatus(414);
        $this->assertSame('route_too_long', self::errorCode($response));

        $excluded = $this->send('GET', '/api/v1/public/' . str_repeat('x', 2100));
        $excluded->assertStatus(414);
    }

    public function test_invalid_query_names_on_sealed_routes(): void
    {
        $login = $this->login();
        // A conforming client cannot seal such a name; send a valid payload with a forged query string.
        $sealed = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/notes?a=1')['sealed'];
        $response = $this->send('GET', '/api/v1/notes?a.b=1', ['authorization' => 'Bearer ' . $login['token'], 'x-sealcomms-proof' => \Sealcomms\Client\RequestSealer::seal($login['binding'], self::NOW, 'GET', '/api/v1/notes', 'a=1')->payload]);

        $response->assertStatus(400);
        $this->assertSame('invalid_query', self::errorCode($response));
    }

    public function test_handshake_prefix_shares_are_mapped_and_validated(): void
    {
        $this->reconfigure(['handshake_prefix_shares' => 'v4/24=10']);
        $this->assertSame('secure', $this->details()->json('sealcomms.state'));

        $this->reconfigure(['handshake_prefix_shares' => 'v9/1=5']);
        $this->assertSame('misconfigured', $this->details()->json('sealcomms.state'));
    }

    public function test_invalid_patterns_and_uncovered_published_exclusions_are_misconfigured(): void
    {
        $this->reconfigure(['excluded_routes' => ['/a/**/b/**']]);
        $this->assertSame('misconfigured', $this->details()->json('sealcomms.state'));

        $this->reconfigure(['excluded_routes' => ['/v1/public/**'], 'published_exclusions' => ['/v1/other/*']]);
        $this->assertSame('misconfigured', $this->details()->json('sealcomms.state'));

        $this->reconfigure(['published_exclusions' => ['/v1/public/**']]);
        $this->assertSame('secure', $this->details()->json('sealcomms.state'));
    }

    public function test_n3_predis_prefix_applies_once_to_commands_and_scripts(): void
    {
        $redis = new FakePredis(fn (): int => $this->clock->now()->getTimestamp(), ['prefix' => 'app_database_']);
        $this->app->instance(SealcommsServiceProvider::REDIS_CLIENT, static fn (string $c): object => $redis);
        $this->reconfigure(['nonce_store' => 'redis', 'require_shared_store' => null]);
        $store = $this->app->make(NonceStore::class);

        $this->assertTrue($store->add('sealcomms:nonce:x', 60));
        $this->assertFalse($store->add('sealcomms:nonce:x', 60));
        $store->put('sealcomms:handshake:h', 'secret', 60);
        $this->assertSame('secret', $store->take('sealcomms:handshake:h'));
        $this->assertNull($store->take('sealcomms:handshake:h'));
        $this->assertSame(1, $store->increment('sealcomms:bucket:b', 1, 60));
        $this->assertSame(0, $store->increment('sealcomms:bucket:b', -1, 60));

        foreach (array_keys($redis->data) as $key) {
            $this->assertStringStartsWith('app_database_sealcomms:', $key);
            $this->assertStringNotContainsString('app_database_app_database_', $key);
        }
        $this->assertArrayHasKey('app_database_sealcomms:bucket:b', $redis->data);

        $login = $this->login();
        $first = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/notes');
        $this->assertSame(200, $this->open($login['binding'], $first['sealed'], $first['response'])['status']);
        $this->assertSame('replayed', self::errorCode($this->sendSealed($first['sealed'], 'GET', '/api/v1/notes', ['authorization' => 'Bearer ' . $login['token']])));
    }

    public function test_phpredis_prefix_integration(): void
    {
        if (!extension_loaded('redis')) {
            $this->markTestSkipped('ext-redis is not loaded');
        }
        $client = new \Redis();
        try {
            $client->connect((string) (getenv('SEALCOMMS_TEST_REDIS_HOST') ?: '127.0.0.1'), (int) (getenv('SEALCOMMS_TEST_REDIS_PORT') ?: 16380), 1.0);
        } catch (\Throwable) {
            $this->markTestSkipped('no Redis server');
        }
        $client->select(15);
        $client->setOption(\Redis::OPT_PREFIX, 'sealcomms_test_');
        $store = new \Sealcomms\Store\RedisNonceStore($client, '', 'redis://test');
        $key = 'sealcomms:it:' . bin2hex(random_bytes(4));
        $store->put($key, 'v', 30);
        $this->assertSame('v', $store->take($key));
        $this->assertSame(2, $store->increment($key . ':n', 2, 30));
        $client->setOption(\Redis::OPT_PREFIX, '');
        $this->assertSame('2', $client->get('sealcomms_test_' . $key . ':n'));
        $client->del('sealcomms_test_' . $key . ':n');
    }

    public function test_strong_etags_are_used_and_weak_ones_ignored(): void
    {
        $login = $this->login();
        $strong = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/etag/strong');
        $file = $this->open($login['binding'], $strong['sealed'], $strong['response'], $strong['response']->headers->get('x-sealcomms-envelope'))['file'];
        $this->assertSame('v-42', $file['etag']);

        $weak = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/etag/weak');
        $file = $this->open($login['binding'], $weak['sealed'], $weak['response'], $weak['response']->headers->get('x-sealcomms-envelope'))['file'];
        $this->assertNotSame('weak', $file['etag']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32,}$/', $file['etag']);
    }

    public function test_storage_download_helper_on_a_local_disk_lets_the_core_digest(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('report.txt', 'storage body');
        $login = $this->login();
        $result = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/storage');

        $file = $this->open($login['binding'], $result['sealed'], $result['response'], $result['response']->headers->get('x-sealcomms-envelope'))['file'];
        $this->assertSame('report.txt', $file['name']);
        $this->assertSame(12, $file['size']);
        $this->assertNull(\Sealcomms\Laravel\Sealcomms::strongEtag(Storage::disk('local'), 'report.txt'));
    }

    public function test_incident_state_directory_is_private(): void
    {
        $this->app->make(\Sealcomms\Incident\IncidentStateStore::class);
        $dir = $this->scratch . '/incidents';

        $this->assertDirectoryExists($dir);
        $this->assertSame('0700', substr(sprintf('%o', fileperms($dir)), -4));
    }
}
