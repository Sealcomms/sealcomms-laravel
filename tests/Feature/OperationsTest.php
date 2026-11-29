<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Storage;
use Sealcomms\Laravel\Support\TempDirectory;
use Sealcomms\Laravel\Tests\TestCase;

/**
 * Temporary directory, scheduled prune and trusted proxies.
 */
final class OperationsTest extends TestCase
{
    public function test_uploads_use_the_dedicated_private_directory_and_leave_nothing(): void
    {
        Storage::fake('local');
        $login = $this->login();
        $result = $this->multipart($login['token'], $login['binding'], '/api/v1/upload', ['title' => 'x'], [
            ['field' => 'doc', 'name' => 'x.bin', 'type' => 'application/octet-stream', 'content' => 'abc'],
        ]);

        $this->assertSame(200, $this->open($login['binding'], $result['sealed'], $result['response'])['status']);
        $dir = $this->app->make(TempDirectory::class)->path;
        $this->assertSame($this->scratch . '/tmp', $dir);
        $this->assertSame('0700', substr(sprintf('%o', fileperms($dir)), -4));
        $this->assertSame([], glob($dir . '/*'));
    }

    public function test_tracked_files_are_swept_at_terminate_or_shutdown(): void
    {
        $temp = $this->app->make(TempDirectory::class);
        $file = $temp->ensure() . '/sealcomms-left';
        file_put_contents($file, 'x');
        $temp->track($file);

        $this->app->terminate();
        $this->assertFileDoesNotExist($file);
    }

    public function test_prune_deletes_only_stale_files(): void
    {
        $temp = $this->app->make(TempDirectory::class);
        $dir = $temp->ensure();
        file_put_contents($dir . '/old', 'x');
        touch($dir . '/old', time() - 7200);
        file_put_contents($dir . '/new', 'x');

        $this->artisan('sealcomms:prune-temp')->expectsOutputToContain('1 stale file(s) deleted')->assertSuccessful();
        $this->assertFileDoesNotExist($dir . '/old');
        $this->assertFileExists($dir . '/new');
    }

    public function test_prune_is_scheduled_hourly(): void
    {
        $events = $this->app->make(Schedule::class)->events();
        $commands = array_filter($events, static fn ($e): bool => str_contains((string) $e->command, 'sealcomms:prune-temp'));

        $this->assertCount(1, $commands);
        $this->assertSame('0 * * * *', array_values($commands)[0]->expression);
    }

    public function test_laravel_trust_proxies_stays_off_by_default(): void
    {
        $this->app['config']->set('sealcomms.trusted_proxies', '10.0.0.0/8');
        (new \Sealcomms\Laravel\SealcommsServiceProvider($this->app))->boot();

        $response = $this->send('GET', '/api/v1/public/ip', ['x-forwarded-for' => '198.51.100.9'], null, ['REMOTE_ADDR' => '10.1.2.3']);
        $this->assertSame('10.1.2.3', $response->json('ip'));
    }

    public function test_opt_in_trusts_only_ip_and_scheme_headers(): void
    {
        $this->app['config']->set('sealcomms.trusted_proxies', '10.0.0.0/8');
        $this->app['config']->set('sealcomms.trusted_proxies_apply_to_laravel', true);
        (new \Sealcomms\Laravel\SealcommsServiceProvider($this->app))->boot();

        $headers = ['x-forwarded-for' => '198.51.100.9', 'x-forwarded-proto' => 'https', 'x-forwarded-host' => 'evil.example'];
        $trusted = $this->send('GET', '/api/v1/public/ip', $headers, null, ['REMOTE_ADDR' => '10.1.2.3', 'HTTPS' => 'off']);
        $this->assertSame('198.51.100.9', $trusted->json('ip'));
        $this->assertTrue($trusted->json('secure'));
        $this->assertSame('app.example.test', $trusted->json('host'));

        $direct = $this->send('GET', '/api/v1/public/ip', ['x-forwarded-for' => '198.51.100.9'], null, ['REMOTE_ADDR' => '203.0.113.7']);
        $this->assertSame('203.0.113.7', $direct->json('ip'));
    }

    public function test_forwarded_host_needs_the_explicit_trust_host_option(): void
    {
        $this->app['config']->set('sealcomms.trusted_proxies', '10.0.0.0/8');
        $this->app['config']->set('sealcomms.trusted_proxies_apply_to_laravel', true);
        $this->app['config']->set('sealcomms.trusted_proxies_trust_host', true);
        (new \Sealcomms\Laravel\SealcommsServiceProvider($this->app))->boot();

        $response = $this->send('GET', '/api/v1/public/ip', ['x-forwarded-host' => 'public.example'], null, ['REMOTE_ADDR' => '10.1.2.3']);
        $this->assertSame('public.example', $response->json('host'));
    }
}
