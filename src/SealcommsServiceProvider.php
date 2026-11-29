<?php

declare(strict_types=1);

namespace Sealcomms\Laravel;

use Illuminate\Cache\CacheManager;
use Illuminate\Cache\RateLimiter as IlluminateRateLimiter;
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
use Sealcomms\Laravel\Console\CheckCommand;
use Sealcomms\Laravel\Console\GenerateKeysCommand;
use Sealcomms\Laravel\Console\WatchCommand;
use Sealcomms\Laravel\Contracts\SessionBinding;
use Sealcomms\Laravel\Events\IncidentOccurred;
use Sealcomms\Laravel\Http\InputNormalizer;
use Sealcomms\Laravel\Http\Middleware\SealcommsMiddleware;
use Sealcomms\Laravel\Http\RequestBridge;
use Sealcomms\Laravel\Incidents\LaravelEventDispatcher;
use Sealcomms\Laravel\Listeners\LogIncident;
use Sealcomms\Laravel\RateLimit\LaravelRateLimiter;
use Sealcomms\Laravel\Session\CoreSessionBinding;
use Sealcomms\Laravel\Session\SanctumSessionBinding;
use Sealcomms\Laravel\Store\CacheNonceStore;
use Sealcomms\Laravel\Support\ConfigFactory;
use Sealcomms\Server\NullInputNormalizer;
use Sealcomms\Server\SealcommsServer;
use Sealcomms\Store\NonceStore;
use Sealcomms\Time\SystemClock;
use Throwable;

final class SealcommsServiceProvider extends ServiceProvider
{
    /** Container key of the PSR-20 clock used by the core (tests bind a frozen clock here). */
    public const CLOCK = 'sealcomms.clock';

    private const SHARED_DRIVERS = ['redis', 'database', 'memcached', 'dynamodb'];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/sealcomms.php', 'sealcomms');

        $this->app->singleton(Config::class, function (Container $app): Config {
            $settings = (array) $app['config']->get('sealcomms', []);

            return ConfigFactory::make($settings, ConfigFactory::isProduction(
                (string) $app['env'],
                array_values((array) ($settings['production_environments'] ?? ['production'])),
            ));
        });

        $this->app->bindIf(self::CLOCK, static fn (): ClockInterface => new SystemClock(), true);

        $this->app->singleton(NonceStore::class, function (Container $app): ?NonceStore {
            $name = $app->make(Config::class)->nonceStoreName;

            return $this->cacheNonceStore($app, $name);
        });

        $this->app->singleton(SessionBinding::class, function (Container $app): SessionBinding {
            $class = (string) $app['config']->get('sealcomms.session_binding', SanctumSessionBinding::class);
            if ($class === SanctumSessionBinding::class) {
                $expiration = $app['config']->get('sanctum.expiration');

                return new SanctumSessionBinding(
                    $app->make(Encrypter::class),
                    (string) $app['config']->get('sealcomms.sanctum.column', 'sealcomms_binding'),
                    is_numeric($expiration) ? (int) $expiration : null,
                );
            }

            return $app->make($class);
        });

        $this->app->singleton(SealcommsServer::class, function (Container $app): SealcommsServer {
            $config = $app->make(Config::class);
            $store = $app->make(NonceStore::class);

            return new SealcommsServer(
                $config,
                $store,
                new CoreSessionBinding($app->make(SessionBinding::class)),
                new LaravelEventDispatcher($app->make(Dispatcher::class)),
                $app->make(self::CLOCK),
                $this->rateLimiter($app, $config),
                new NullInputNormalizer(),
                null,
                $app->make('log'),
            );
        });

        $this->app->singleton(RequestBridge::class);

        $this->app->singleton(CoreMiddleware::class, function (Container $app): CoreMiddleware {
            $bridge = $app->make(RequestBridge::class);
            $tempDir = $app['config']->get('sealcomms.temp_dir');

            return new CoreMiddleware($app->make(SealcommsServer::class), $bridge->factory, $bridge->factory, $bridge->factory, [
                'route_name_resolver' => static fn ($request): ?string => $request->getAttribute(RequestBridge::ROUTE_NAME),
                'temp_dir' => is_string($tempDir) && $tempDir !== '' ? $tempDir : null,
            ]);
        });

        $this->app->singleton(InputNormalizer::class, function (Container $app): InputNormalizer {
            $list = $app['config']->get('sealcomms.normalizers');

            return new InputNormalizer($app, is_array($list) ? array_values($list) : null);
        });

        $this->app->singleton(Sealcomms::class, static fn (Container $app): Sealcomms => new Sealcomms(
            $app->make(SealcommsServer::class),
            $app->make(SessionBinding::class),
        ));
    }

    public function boot(): void
    {
        $this->publishes([__DIR__ . '/../config/sealcomms.php' => $this->app->configPath('sealcomms.php')], ['sealcomms', 'sealcomms-config']);
        $this->publishes([
            __DIR__ . '/../database/migrations/add_sealcomms_binding_to_personal_access_tokens_table.php.stub' => $this->app->databasePath('migrations/' . date('Y_m_d_His') . '_add_sealcomms_binding_to_personal_access_tokens_table.php'),
        ], ['sealcomms', 'sealcomms-migrations']);

        /** @var Router $router */
        $router = $this->app->make('router');
        $router->aliasMiddleware('sealcomms', SealcommsMiddleware::class);
        if (!$router->hasMacro('sealcomms')) {
            $router->macro('sealcomms', fn () => $this->middleware('sealcomms'));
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
            $proxies = array_values(array_filter(array_map('trim', explode(',', (string) $this->app['config']->get('sealcomms.trusted_proxies', '')))));
            if ($proxies !== [] && method_exists(TrustProxies::class, 'at')) {
                TrustProxies::at($proxies);
            }
        }

        if ($this->app->runningInConsole()) {
            $this->commands([GenerateKeysCommand::class, CheckCommand::class, WatchCommand::class]);
        }
    }

    /**
     * Runs before authentication (a protected route without a session answers 401 missing_key)
     * and after the session middleware (custom bindings may read the session).
     */
    private function registerPriority(): void
    {
        if (!$this->app->bound(Kernel::class)) {
            return;
        }
        $kernel = $this->app->make(Kernel::class);
        if (method_exists($kernel, 'addToMiddlewarePriorityBefore')) {
            $kernel->addToMiddlewarePriorityBefore(AuthenticatesRequests::class, SealcommsMiddleware::class);
        } elseif (method_exists($kernel, 'prependToMiddlewarePriority')) {
            $kernel->prependToMiddlewarePriority(SealcommsMiddleware::class);
        }
    }

    private function cacheNonceStore(Container $app, string $name): ?NonceStore
    {
        $stores = (array) $app['config']->get('cache.stores', []);
        if (!isset($stores[$name]) || !is_array($stores[$name])) {
            return null;
        }
        try {
            $repository = $app->make(CacheManager::class)->store($name);
        } catch (Throwable) {
            return null;
        }
        $override = $app['config']->get('sealcomms.nonce_store_shared');
        $shared = is_bool($override) ? $override : in_array($stores[$name]['driver'] ?? null, self::SHARED_DRIVERS, true);

        return new CacheNonceStore($repository, $shared, 600);
    }

    private function rateLimiter(Container $app, Config $config): ?LaravelRateLimiter
    {
        $name = $app['config']->get('sealcomms.rate_limit_store') ?: $config->nonceStoreName;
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
