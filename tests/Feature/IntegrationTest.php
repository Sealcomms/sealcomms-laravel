<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Feature;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Log;
use Sealcomms\Laravel\Http\Middleware\SealcommsMiddleware;
use Sealcomms\Laravel\Tests\Support\Vectors;
use Sealcomms\Laravel\Tests\TestCase;

final class IntegrationTest extends TestCase
{
    public function test_middleware_alias_priority_and_endpoint_routes(): void
    {
        $router = $this->app['router'];
        $this->assertSame(SealcommsMiddleware::class, $router->getMiddleware()['sealcomms']);
        $priority = $this->app->make(Kernel::class)->getMiddlewarePriority();
        $this->assertLessThan(
            array_search(\Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class, $priority, true),
            array_search(SealcommsMiddleware::class, $priority, true),
        );
        foreach (['sealcomms.details', 'sealcomms.handshake', 'sealcomms.client-incidents', 'sealcomms.incidents'] as $name) {
            $this->assertTrue($router->has($name), $name);
        }
        $this->assertSame('/api/sealcomms/details', route('sealcomms.details', [], false));
    }

    public function test_incidents_are_logged_on_the_configured_channel_without_secrets(): void
    {
        Log::shouldReceive('log')->once()->withArgs(function (string $level, string $message, array $context): bool {
            return $level === 'info' && $message === 'sealcomms incident: missing_key'
                && $context['type'] === 'missing_key' && !array_key_exists('token', $context['context']);
        });

        $this->send('GET', '/api/v1/notes', ['authorization' => 'Bearer 1|secret-token', 'x-sealcomms-proof' => base64_encode(random_bytes(64))]);
    }

    public function test_audience_uses_forwarded_host_only_from_trusted_proxies(): void
    {
        $this->reconfigure(['trusted_proxies' => '10.0.0.1']);
        $headers = ['x-forwarded-host' => 'app.example.test:8443', 'x-forwarded-proto' => 'https'];

        $trusted = $this->send('GET', '/api/sealcomms/details', $headers, null, ['REMOTE_ADDR' => '10.0.0.1']);
        $this->assertSame('app.example.test:8443', $trusted->json('sealcomms.statement.audience'));

        $untrusted = $this->send('GET', '/api/sealcomms/details', $headers, null, ['REMOTE_ADDR' => '203.0.113.9']);
        $this->assertSame('app.example.test', $untrusted->json('sealcomms.statement.audience'));
    }

    public function test_handshake_signature_matches_the_custom_port_vector_audience(): void
    {
        $this->host = 'app.example.test:8443';
        $handshake = $this->handshake();

        $verified = \Sealcomms\Client\HandshakeVerifier::verify($handshake, Vectors::key('signing_current')['public_key_b64'], 'app.example.test:8443', self::NOW);
        $this->assertSame('ok', $verified->result);
    }

    public function test_cleared_mount_path_moves_the_endpoints(): void
    {
        $this->assertSame('/api', $this->app->make(\Sealcomms\Config\Config::class)->mountPath);
        $this->reconfigure(['api_mount' => '/']);
        $this->assertSame('', $this->app->make(\Sealcomms\Config\Config::class)->mountPath);

        // Deprecated alias of an older published config.
        $this->reconfigure(['api_mount' => null, 'mount_path' => '/v2']);
        $this->assertSame('/v2', $this->app->make(\Sealcomms\Config\Config::class)->mountPath);
        $this->reconfigure(['mount_path' => null]);
        $this->assertSame('/api', $this->app->make(\Sealcomms\Config\Config::class)->mountPath);
    }

    public function test_config_and_migration_are_publishable(): void
    {
        $paths = \Illuminate\Support\ServiceProvider::pathsToPublish(\Sealcomms\Laravel\SealcommsServiceProvider::class, 'sealcomms-config');
        $this->assertCount(1, $paths);
        $this->assertFileExists(array_key_first($paths));
        $migrations = \Illuminate\Support\ServiceProvider::pathsToPublish(\Sealcomms\Laravel\SealcommsServiceProvider::class, 'sealcomms-migrations');
        $this->assertStringEndsWith('_add_sealcomms_binding_to_personal_access_tokens_table.php', (string) array_values($migrations)[0]);
    }

    public function test_attach_is_a_noop_outside_handshake_routes(): void
    {
        $request = \Illuminate\Http\Request::create('/x');

        $this->assertFalse(\Sealcomms\Laravel\Facades\Sealcomms::attach($request, 1));
        $this->assertFalse(\Sealcomms\Laravel\Facades\Sealcomms::isSealed($request));
    }
}
