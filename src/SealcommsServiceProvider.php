<?php

declare(strict_types=1);

namespace Sealcomms\Laravel;

use Illuminate\Cache\CacheManager;
use Illuminate\Cache\RateLimiter as IlluminateRateLimiter;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;
use Sealcomms\Config\Config;
use Sealcomms\Http\SealcommsMiddleware as CoreMiddleware;
use Sealcomms\Incident\IncidentStateStores;
use Sealcomms\Incident\IncidentStateStore;
use Sealcomms\Laravel\Console\CheckCommand;
use Sealcomms\Laravel\Console\ClearIncidentsCommand;
use Sealcomms\Laravel\Console\GenerateKeysCommand;
use Sealcomms\Laravel\Console\PruneTempCommand;
use Sealcomms\Laravel\Console\WatchCommand;
use Sealcomms\Laravel\Contracts\SessionBinding;
use Sealcomms\Laravel\Events\IncidentOccurred;
use Sealcomms\Laravel\Http\InputNormalizer;
use Sealcomms\Laravel\Http\Middleware\ConfirmSealcommsSession;
use Sealcomms\Laravel\Http\Middleware\GuardProtectedResponses;
use Sealcomms\Laravel\Http\Middleware\SealcommsMiddleware;
use Sealcomms\Laravel\Http\SealedRoutes;
use Sealcomms\Laravel\Http\RequestBridge;
use Sealcomms\Laravel\Incidents\LaravelEventDispatcher;
use Sealcomms\Laravel\Listeners\LogIncident;
use Sealcomms\Laravel\RateLimit\LaravelRateLimiter;
use Sealcomms\Laravel\Session\CoreSessionBinding;
use Sealcomms\Laravel\Session\SanctumSessionBinding;
use Sealcomms\Laravel\Store\CacheNonceStore;
use Sealcomms\Laravel\Store\LazyNonceStore;
use Sealcomms\Laravel\Store\StoreIdentity;
use Sealcomms\Laravel\Support\ConfigFactory;
use Sealcomms\Laravel\Support\TempDirectory;
use Sealcomms\Server\NullInputNormalizer;
use Sealcomms\Server\SealcommsServer;
use Sealcomms\Store\NonceStore;
use Sealcomms\Store\RedisNonceStore;
use Sealcomms\Time\SystemClock;
use Throwable;

final class SealcommsServiceProvider extends ServiceProvider
{
    /** Container key of the PSR-20 clock used by the core (tests bind a frozen clock here). */
    public const CLOCK = 'sealcomms.clock';

    /** Container key of a callable(string $connection): object returning the raw Predis / phpredis client. */
    public const REDIS_CLIENT = 'sealcomms.redis_client';

    private const SHARED_DRIVERS = ['redis', 'database', 'memcached', 'dynamodb'];

    /** Middleware ordered after sealcomms by priority, so their own answers are sealed. */
    public const INNER_MIDDLEWARE = [
        'Laravel\\Sanctum\\Http\\Middleware\\EnsureFrontendRequestsAreStateful',
        'Illuminate\\Foundation\\Http\\Middleware\\ValidateCsrfToken',
        'Illuminate\\Foundation\\Http\\Middleware\\VerifyCsrfToken',
    ];

    /** Eviction policy reported for cache drivers that are not Redis. */
    private const DRIVER_EVICTION = ['database' => 'noeviction', 'dynamodb' => 'noeviction', 'file' => 'noeviction', 'array' => 'noeviction', 'memcached' => 'memcached-lru'];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/sealcomms.php', 'sealcomms');
        $this->defineRedisConnection();

        $this->app->singleton(StoreIdentity::class, static fn (Container $app): StoreIdentity => new StoreIdentity($app['config']));

        $this->app->singleton(Config::class, static function (Container $app): Config {
            return ConfigFactory::make(
                (array) $app['config']->get('sealcomms', []),
                (string) $app['env'],
                $app->make(StoreIdentity::class)->hostStores(),
            );
        });

        $this->app->bindIf(self::CLOCK, static fn (): ClockInterface => new SystemClock(), true);
        $this->app->bindIf(self::REDIS_CLIENT, static fn (Container $app): \Closure => static fn (string $connection): object => $app->make('redis')->connection($connection)->client(), true);

        $this->app->singleton(NonceStore::class, fn (Container $app): ?NonceStore => $this->nonceStore($app, $app->make(Config::class)->nonceStoreName));

        $this->app->singleton(SessionBinding::class, static function (Container $app): SessionBinding {
            $class = (string) $app['config']->get('sealcomms.session_binding', SanctumSessionBinding::class);
            if ($class === SanctumSessionBinding::class) {
                $expiration = $app['config']->get('sanctum.expiration');

                return new SanctumSessionBinding(
                    $app->make(Encrypter::class),
                    (string) $app['config']->get('sealcomms.sanctum.column', 'sealcomms_binding'),
                    is_numeric($expiration) ? (int) $expiration : null,
                    (string) $app['config']->get('sealcomms.sanctum.bff_client_column', 'sealcomms_bff_client'),
                );
            }

            return $app->make($class);
        });

        $this->app->singleton(TempDirectory::class, static function (Container $app): TempDirectory {
            $dir = $app['config']->get('sealcomms.temp_dir');

            return new TempDirectory(is_string($dir) && $dir !== '' ? rtrim($dir, '/\\') : $app->storagePath('app/sealcomms-tmp'));
        });

        $this->app->singleton(IncidentStateStore::class, static function (Container $app): IncidentStateStore {
            $path = self::incidentStateDir($app);
            if (!is_dir($path)) {
                @mkdir($path, 0700, true);
            }
            self::repairIncidentStateDir($path, $app->make('log'));

            return IncidentStateStores::default($path, self::trustIncidentStateOwner($app), $app->make('log'));
        });

        $this->app->singleton(SealcommsServer::class, function (Container $app): SealcommsServer {
            $config = $app->make(Config::class);

            return new SealcommsServer(
                $config,
                $app->make(NonceStore::class),
                new CoreSessionBinding($app->make(SessionBinding::class)),
                new LaravelEventDispatcher($app->make(Dispatcher::class)),
                $app->make(self::CLOCK),
                $this->rateLimiter($app, $config),
                new NullInputNormalizer(),
                null,
                $app->make('log'),
                $app->make(IncidentStateStore::class),
            );
        });

        $this->app->singleton(RequestBridge::class);
        $this->app->singleton(SealedRoutes::class, static fn (Container $app): SealedRoutes => new SealedRoutes($app->make('router')));

        $this->app->singleton(CoreMiddleware::class, static function (Container $app): CoreMiddleware {
            $bridge = $app->make(RequestBridge::class);

            return new CoreMiddleware($app->make(SealcommsServer::class), $bridge->factory, $bridge->factory, $bridge->factory, [
                'route_name_resolver' => static fn ($request): ?string => $request->getAttribute(RequestBridge::ROUTE_NAME),
                'temp_dir' => $app->make(TempDirectory::class)->path,
            ]);
        });

        $this->app->singleton(InputNormalizer::class, static function (Container $app): InputNormalizer {
            $list = $app['config']->get('sealcomms.normalizers');

            return new InputNormalizer($app, is_array($list) ? array_values($list) : null);
        });

        $this->app->singleton(Sealcomms::class, static fn (Container $app): Sealcomms => new Sealcomms(
            $app->make(SealcommsServer::class),
            $app->make(SessionBinding::class),
        ));
    }

    private static bool $emptyFlagWarned = false;

    /** @var array<string, true> directories whose mode was repaired in this process */
    private static array $repairedDirs = [];

    public function boot(): void
    {
        $this->warnAboutEmptyEnabledFlag();

        $this->publishes([__DIR__ . '/../config/sealcomms.php' => $this->app->configPath('sealcomms.php')], ['sealcomms', 'sealcomms-config']);
        $this->publishes([
            __DIR__ . '/../database/migrations/add_sealcomms_binding_to_personal_access_tokens_table.php.stub' => $this->app->databasePath('migrations/' . date('Y_m_d_His') . '_add_sealcomms_binding_to_personal_access_tokens_table.php'),
        ], ['sealcomms', 'sealcomms-migrations']);

        /** @var Router $router */
        $router = $this->app->make('router');
        $router->aliasMiddleware('sealcomms', SealcommsMiddleware::class);
        $router->aliasMiddleware('sealcomms.confirm', ConfirmSealcommsSession::class);
        if (!$router->hasMacro('sealcomms')) {
            $router->macro('sealcomms', fn () => $this->middleware(['sealcomms', 'sealcomms.confirm']));
        }
        $this->registerPriority();

        if ($this->app['config']->get('sealcomms.routes.register', true)) {
            $this->loadRoutesFrom(__DIR__ . '/../routes/sealcomms.php');
        }

        if ($this->app['config']->get('sealcomms.incidents.log', true)) {
            $this->app->make(Dispatcher::class)->listen(IncidentOccurred::class, function (IncidentOccurred $event): void {
                $channel = $this->app['config']->get('sealcomms.incidents.log_channel');
                (new LogIncident($this->app->make('log'), is_string($channel) ? $channel : null))->handle($event);
            });
        }

        if ($this->app['config']->get('sealcomms.trusted_proxies_apply_to_laravel', false)) {
            $this->applyTrustedProxies();
        }

        if (method_exists($this->app, 'terminating')) {
            $this->app->terminating(function (): void {
                if ($this->app->resolved(TempDirectory::class)) {
                    $this->app->make(TempDirectory::class)->sweepTracked();
                }
            });
        }

        if ($this->app->runningInConsole()) {
            $this->commands([GenerateKeysCommand::class, CheckCommand::class, WatchCommand::class, PruneTempCommand::class, ClearIncidentsCommand::class]);
            if ($this->app['config']->get('sealcomms.schedule_prune', true)) {
                $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                    $schedule->command('sealcomms:prune-temp')->hourly()->withoutOverlapping();
                });
            }
        }
    }

    /**
     * Explicit incident state directory: incident_state_dir, the deprecated incidents.state_path, or
     * storage/framework/sealcomms/incidents.
     */
    public static function incidentStateDir(Container $app): string
    {
        foreach (['sealcomms.incident_state_dir', 'sealcomms.incidents.state_path'] as $key) {
            $value = $app['config']->get($key);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return $app->storagePath('framework/sealcomms/incidents');
    }

    /**
     * Hands SEALCOMMS_TRUSTED_PROXIES to Laravel's TrustProxies (N9). Only X-Forwarded-For and
     * X-Forwarded-Proto are trusted, unless trusted_proxies_trust_host is on, which requires the
     * host to be restricted with TrustHosts (otherwise a forged X-Forwarded-Host reaches URL generation).
     */
    private function applyTrustedProxies(): void
    {
        $config = $this->app['config'];
        $proxies = array_values(array_filter(array_map('trim', explode(',', (string) $config->get('sealcomms.trusted_proxies', '')))));
        if ($proxies === [] || !method_exists(TrustProxies::class, 'at')) {
            return;
        }
        TrustProxies::at($proxies);
        if (method_exists(TrustProxies::class, 'withHeaders')) {
            $headers = \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR | \Illuminate\Http\Request::HEADER_X_FORWARDED_PROTO;
            if ($config->get('sealcomms.trusted_proxies_trust_host', false)) {
                $headers |= \Illuminate\Http\Request::HEADER_X_FORWARDED_HOST | \Illuminate\Http\Request::HEADER_X_FORWARDED_PORT;
            }
            TrustProxies::withHeaders($headers);
        }
    }

    /**
     * Defines the dedicated "sealcomms" Redis connection from config('sealcomms.redis') when the
     * application did not define it in config/database.php.
     */
    private function defineRedisConnection(): void
    {
        $config = $this->app['config'];
        $name = (string) $config->get('sealcomms.redis_connection', 'sealcomms');
        if ($config->get('database.redis.' . $name) !== null) {
            return;
        }
        $settings = array_filter((array) $config->get('sealcomms.redis', []), static fn ($v): bool => $v !== null && $v !== '');
        $config->set('database.redis.' . $name, $settings + ['host' => '127.0.0.1', 'port' => '6379', 'database' => '3']);
    }

    /**
     * Before authentication (a protected route without a session answers 401 missing_key) and after
     * the session middleware; the confirmation runs right after authentication.
     */
    private function registerPriority(): void
    {
        if (!$this->app->bound(Kernel::class)) {
            return;
        }
        $kernel = $this->app->make(Kernel::class);
        if (method_exists($kernel, 'prependMiddleware') && !$kernel->hasMiddleware(GuardProtectedResponses::class)) {
            $kernel->prependMiddleware(GuardProtectedResponses::class);
        }
        if (method_exists($kernel, 'addToMiddlewarePriorityBefore') && method_exists($kernel, 'addToMiddlewarePriorityAfter')) {
            $kernel->addToMiddlewarePriorityBefore(AuthenticatesRequests::class, SealcommsMiddleware::class);
            $kernel->addToMiddlewarePriorityAfter(AuthenticatesRequests::class, ConfirmSealcommsSession::class);
        }
        // F2: middleware that answer on their own (Sanctum's stateful frontend with its CSRF check, CSRF
        // validation) must run inside sealcomms, whatever the app or other packages (Sanctum prepends
        // itself to the priority list) did. Applied once every provider has booted.
        $this->app->booted(static function () use ($kernel): void {
            self::placeInnerMiddleware($kernel);
        });
        // Group-level registration: responses of the group's own middleware (CSRF 419, throttle 429,
        // validation in earlier middleware) are sealed too. Priority keeps auth after sealcomms and the
        // confirm step after auth.
        $group = $this->app['config']->get('sealcomms.middleware_group', 'api');
        if (is_string($group) && $group !== '' && method_exists($kernel, 'prependMiddlewareToGroup') && method_exists($kernel, 'getMiddlewareGroups')
            && array_key_exists($group, $kernel->getMiddlewareGroups())) {
            $kernel->prependMiddlewareToGroup($group, SealcommsMiddleware::class);
            $kernel->appendMiddlewareToGroup($group, ConfirmSealcommsSession::class);
        }
    }

    /**
     * PHPUnit turns <env name="SEALCOMMS_ENABLED" value="false"/> into an empty string, and an empty
     * value keeps encryption ON (SPEC 4.4). Warn once per process in the testing environment.
     */
    private function warnAboutEmptyEnabledFlag(): void
    {
        if (self::$emptyFlagWarned || (string) $this->app['env'] !== 'testing') {
            return;
        }
        $raw = \Illuminate\Support\Env::get('SEALCOMMS_ENABLED');
        if ($raw !== '' || $this->app['config']->get('sealcomms.enabled') !== '') {
            return;
        }
        self::$emptyFlagWarned = true;
        $this->app->make('log')->warning('sealcomms: SEALCOMMS_ENABLED is set but empty, so encryption stays ON. In phpunit.xml use value="0" or value="off": PHPUnit turns value="false" into an empty string.');
    }

    /**
     * @internal resets the once-per-process warnings (tests)
     */
    public static function resetWarnings(): void
    {
        self::$emptyFlagWarned = false;
        self::$repairedDirs = [];
    }

    /**
     * A deployment step like "chmod -R 775 storage" widens the incident state directory, which the
     * core then refuses. When the directory is a real directory owned by the process user, its mode
     * is set back to 0700 (logged once per process). Anything else (a symlink, another owner, no
     * ext-posix to tell the owner) is left untouched, so the core still fails closed.
     */
    public static function repairIncidentStateDir(string $path, ?\Psr\Log\LoggerInterface $logger = null): bool
    {
        clearstatcache(true, $path);
        if (!is_dir($path) || is_link($path) || !function_exists('posix_geteuid')) {
            return false;
        }
        $mode = fileperms($path) & 0777;
        if ($mode === 0700 || fileowner($path) !== posix_geteuid()) {
            return false;
        }
        if (!@chmod($path, 0700)) {
            return false;
        }
        clearstatcache(true, $path);
        if (!isset(self::$repairedDirs[$path])) {
            self::$repairedDirs[$path] = true;
            $logger?->warning(sprintf('sealcomms: incident state directory mode was %04o; reset to 0700', $mode));
        }

        return true;
    }

    /**
     * incident_state_trust_owner is honoured only when ext-posix is missing (the owner cannot be
     * checked) and the operator opted in; with ext-posix the owner check always applies.
     */
    public static function trustIncidentStateOwner(Container $app): bool
    {
        return !function_exists('posix_geteuid')
            && Config::explicitlyTrue($app['config']->get('sealcomms.incident_state_trust_owner'));
    }

    /**
     * Moves the INNER_MIDDLEWARE right after sealcomms in the priority list.
     */
    public static function placeInnerMiddleware(object $kernel): void
    {
        if (!method_exists($kernel, 'getMiddlewarePriority') || !method_exists($kernel, 'setMiddlewarePriority')) {
            return;
        }
        $priority = array_values(array_filter($kernel->getMiddlewarePriority(), static fn ($m): bool => !in_array($m, self::INNER_MIDDLEWARE, true)));
        $at = array_search(SealcommsMiddleware::class, $priority, true);
        if ($at === false) {
            return;
        }
        $inner = array_values(array_filter(self::INNER_MIDDLEWARE, 'class_exists'));
        array_splice($priority, $at + 1, 0, $inner);
        $kernel->setMiddlewarePriority($priority);
    }

    private function nonceStore(Container $app, string $name): ?NonceStore
    {
        $identities = $app->make(StoreIdentity::class);
        if ($name === 'redis') {
            $connection = (string) $app['config']->get('sealcomms.redis_connection', 'sealcomms');
            if (!is_array($app['config']->get('database.redis.' . $connection))) {
                return null;
            }
            $identity = $identities->redis($connection);

            return new LazyNonceStore(
                static fn (): NonceStore => new RedisNonceStore($app->make(self::REDIS_CLIENT)($connection), '', $identity),
                $identity,
            );
        }
        $stores = (array) $app['config']->get('cache.stores', []);
        if (!isset($stores[$name]) || !is_array($stores[$name])) {
            return null;
        }
        try {
            $repository = $app->make(CacheManager::class)->store($name);
        } catch (Throwable) {
            return null;
        }
        $driver = $stores[$name]['driver'] ?? null;
        $override = $app['config']->get('sealcomms.nonce_store_shared');
        $shared = is_bool($override) ? $override : in_array($driver, self::SHARED_DRIVERS, true);
        $policy = $driver === 'redis' ? null : (self::DRIVER_EVICTION[$driver] ?? null);

        return new CacheNonceStore($repository, $shared, (string) $identities->cacheStore($name), $policy);
    }

    /**
     * Laravel's RateLimiter on "rate_limit_store", or on the nonce store when it is a cache store.
     * With the dedicated Redis nonce store and no rate_limit_store, null lets the core count on the
     * nonce store itself (atomic, shared, fails closed like the nonce checks).
     */
    private function rateLimiter(Container $app, Config $config): ?LaravelRateLimiter
    {
        $name = $app['config']->get('sealcomms.rate_limit_store');
        if (!is_string($name) || $name === '') {
            if ($config->nonceStoreName === 'redis') {
                return null;
            }
            $name = $config->nonceStoreName;
        }
        if (!isset(((array) $app['config']->get('cache.stores', []))[$name])) {
            return null;
        }
        try {
            return new LaravelRateLimiter(new IlluminateRateLimiter($app->make(CacheManager::class)->store($name)));
        } catch (Throwable) {
            return null;
        }
    }
}
