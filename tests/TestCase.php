<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\SanctumServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Sealcomms\Laravel\Events\IncidentOccurred;
use Sealcomms\Laravel\SealcommsServiceProvider;
use Sealcomms\Laravel\Tests\Support\SealcommsClient;
use Sealcomms\Laravel\Tests\Support\TestRoutes;
use Sealcomms\Laravel\Tests\Support\User;
use Sealcomms\Laravel\Tests\Support\Vectors;
use Sealcomms\Server\SealcommsServer;
use Sealcomms\Time\FrozenClock;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;
    use SealcommsClient;

    /** 2026-11-29T12:34:56Z, the timestamp of the spec vectors. */
    public const NOW = 1795955696;

    protected FrozenClock $clock;

    /** @var list<IncidentOccurred> */
    protected array $incidents = [];

    /** Overrides of config/sealcomms.php for the test class. */
    protected array $sealcomms = [];

    protected string $environment = 'testing';

    protected string $scratch;

    protected function setUp(): void
    {
        SealcommsServer::resetProcessState();
        TestRoutes::$actions = 0;
        $this->clock = new FrozenClock(self::NOW);
        $this->scratch = sys_get_temp_dir() . '/sealcomms-laravel-tests-' . bin2hex(random_bytes(6));
        mkdir($this->scratch, 0700, true);
        Carbon::setTestNow(Carbon::createFromTimestamp(self::NOW));
        parent::setUp();
        $this->incidents = [];
        Event::listen(IncidentOccurred::class, function (IncidentOccurred $event): void {
            $this->incidents[] = $event;
        });
    }

    protected function tearDown(): void
    {
        // Incident state lives in a host directory: clear it so no raise leaks into the next test.
        \Illuminate\Support\Facades\Artisan::call('sealcomms:incidents:clear');
        parent::tearDown();
        self::removeTree($this->scratch);
        Carbon::setTestNow();
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
        \Illuminate\Http\Middleware\TrustProxies::flushState();
    }

    protected function getPackageProviders($app): array
    {
        return [SanctumServiceProvider::class, SealcommsServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['Sealcomms' => \Sealcomms\Laravel\Facades\Sealcomms::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['env'] = $this->environment;
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('auth.guards.sanctum', ['driver' => 'sanctum', 'provider' => 'users']);
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('sealcomms', array_replace($app['config']->get('sealcomms', []), [
            'transport_key' => Vectors::key('transport_key')['secret_key_b64'],
            'signing_key' => Vectors::key('signing_current')['secret_key_b64'],
            'nonce_store' => 'array',
            'require_shared_store' => 'false',
            'handshake_routes' => ['/v1/auth/login', '/v1/auth/password-reset'],
            'excluded_routes' => ['/v1/public/**', 'webhooks.*'],
            'temp_dir' => $this->scratch . '/tmp',
            'incidents' => ['log' => true, 'log_channel' => null],
            'incident_state_dir' => $this->scratch . '/incidents',
        ], $this->sealcomms));
        $app->instance(SealcommsServiceProvider::CLOCK, $this->clock);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__) . '/vendor/laravel/sanctum/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/database/migrations');
    }

    protected function defineRoutes($router): void
    {
        TestRoutes::register($router);
    }

    protected static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($dir);
    }

    /**
     * Applies configuration overrides and rebuilds the Sealcomms singletons.
     *
     * @param array<string, mixed> $overrides
     */
    protected function reconfigure(array $overrides, ?string $environment = null): void
    {
        if ($environment !== null) {
            $this->app['env'] = $environment;
        }
        foreach ($overrides as $key => $value) {
            $this->app['config']->set('sealcomms.' . $key, $value);
        }
        foreach ([
            \Sealcomms\Config\Config::class,
            \Sealcomms\Store\NonceStore::class,
            \Sealcomms\Laravel\Contracts\SessionBinding::class,
            \Sealcomms\Laravel\Support\TempDirectory::class,
            \Sealcomms\Incident\IncidentStateStore::class,
            SealcommsServer::class,
            \Sealcomms\Http\SealcommsMiddleware::class,
            \Sealcomms\Laravel\Http\InputNormalizer::class,
            \Sealcomms\Laravel\Sealcomms::class,
        ] as $abstract) {
            $this->app->forgetInstance($abstract);
        }
        \Sealcomms\Laravel\Facades\Sealcomms::clearResolvedInstances();
        SealcommsServer::resetProcessState();
    }

    /**
     * Production environment with a nonce store that passes the dedication check
     * (the application cache moves to the file store).
     *
     * @param array<string, mixed> $overrides
     */
    protected function production(array $overrides = [], string $environment = 'production'): void
    {
        $this->app['config']->set('cache.default', 'file');
        $this->reconfigure($overrides + ['nonce_store_shared' => true], $environment);
    }

    /**
     * @return list<string>
     */
    protected function incidentTypes(): array
    {
        return array_map(static fn (IncidentOccurred $e): string => $e->type->value, $this->incidents);
    }

    protected function incident(string $type): ?IncidentOccurred
    {
        foreach ($this->incidents as $event) {
            if ($event->type->value === $type) {
                return $event;
            }
        }

        return null;
    }
}
