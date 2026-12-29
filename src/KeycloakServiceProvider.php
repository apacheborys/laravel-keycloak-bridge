<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge;

use Apacheborys\KeycloakBridgeCore\Bootstrap\KeycloakBootstrapper;
use Apacheborys\KeycloakBridgeCore\Callsign\CallsignValuePrefixer;
use Apacheborys\KeycloakBridgeCore\Config\ReflectionPropertyReader;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;
use Apacheborys\KeycloakBridgeCore\Events\CacheCatchUpCursorStore;
use Apacheborys\KeycloakBridgeCore\Events\CatchUpCursorStoreInterface;
use Apacheborys\KeycloakBridgeCore\Events\EventsCatchUp;
use Apacheborys\KeycloakBridgeCore\Events\EventsReconciler;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakEventHandler;
use Apacheborys\KeycloakBridgeCore\Events\LocalUserIteratorInterface;
use Apacheborys\KeycloakBridgeCore\Events\WebhookRequestHandler;
use Apacheborys\KeycloakBridgeCore\Jwt\JwtRequestAuthenticator;
use Apacheborys\KeycloakBridgeCore\Mapper\CallsignedLocalUserMapper;
use Apacheborys\KeycloakBridgeCore\Mapper\LocalEntityMapper;
use Apacheborys\KeycloakBridgeCore\SigningKeys\SigningKeyRefresher;
use Apacheborys\KeycloakPhpClient\Event\KeycloakEventFeed;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientFactory;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Mapper\LocalKeycloakUserBridgeMapperInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakRealmServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceFactory;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserIdentifierAttributeServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserManagementServiceInterface;
use Apacheborys\KeycloakPhpClient\ValueObject\KeycloakClientConfig;
use Apacheborys\KeycloakPhpClient\ValueObject\SigningKeyCachePolicy;
use Apacheborys\KeycloakPhpClient\Webhook\WebhookSignatureVerifier;
use Apacheborys\LaravelKeycloakBridge\Auth\KeycloakGuard;
use Apacheborys\LaravelKeycloakBridge\Config\BridgeConfig;
use Apacheborys\LaravelKeycloakBridge\Console\BootstrapCommand;
use Apacheborys\LaravelKeycloakBridge\Console\CheckCommand;
use Apacheborys\LaravelKeycloakBridge\Console\EventsCatchUpCommand;
use Apacheborys\LaravelKeycloakBridge\Console\EventsReconcileCommand;
use Apacheborys\LaravelKeycloakBridge\Console\ExportUsersCommand;
use Apacheborys\LaravelKeycloakBridge\Console\RefreshSigningKeysCommand;
use Apacheborys\LaravelKeycloakBridge\Eloquent\EloquentAttributeReader;
use Apacheborys\LaravelKeycloakBridge\Eloquent\EloquentLocalUserIterator;
use Apacheborys\LaravelKeycloakBridge\Events\LaravelEventSink;
use Apacheborys\LaravelKeycloakBridge\Http\AuthenticateWithKeycloak;
use Apacheborys\LaravelKeycloakBridge\Http\KeycloakEventWebhookController;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Auth\AuthManager;
use Illuminate\Cache\CacheManager;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container as ContainerContract;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Override;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Registers the bridge (TDD-005 §4.5). Every service is a lazy singleton: a wrong configuration fails at the first
 * use, with the core's or the client's message, and `keycloak:check` finds it at deploy time. Nothing here reads
 * env(), so `config:cache` works.
 *
 * The HTTP client is the application's PSR-18 client when the container has one, else Guzzle (shipped with
 * Laravel), with keycloak.http timeouts. The PSR-17 factories are Guzzle's unless the container has its own.
 */
final class KeycloakServiceProvider extends ServiceProvider
{
    public const string GUARD_DRIVER = 'keycloak';

    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/keycloak.php', 'keycloak');

        $this->app->singleton(
            BridgeConfig::class,
            static function (Application $app): BridgeConfig {
                $config = $app->make(Repository::class)->get('keycloak', []);

                return BridgeConfig::fromArray(is_array($config) ? $config : []);
            },
        );

        $this->app->singleton(KeycloakCache::class, static function (Application $app): KeycloakCache {
            $cache = $app->make(CacheManager::class);
            $store = $app->make(BridgeConfig::class)->cacheStore ?? $cache->getDefaultDriver();
            $driver = $app->make(Repository::class)->get('cache.stores.' . $store . '.driver');

            return new KeycloakCache($store, is_string($driver) ? $driver : '', $cache->store($store));
        });

        $this->app->singleton(
            CallsignValuePrefixer::class,
            static fn(Application $app): CallsignValuePrefixer => new CallsignValuePrefixer(
                $app->make(BridgeConfig::class)->callsign,
            ),
        );

        $this->app->singleton(UserEntityConfigs::class, static function (Application $app): UserEntityConfigs {
            $configs = [];
            foreach ($app->make(BridgeConfig::class)->userEntities as $className => $entity) {
                $configs[] = UserEntityConfig::fromArray(
                    $className,
                    $entity,
                    is_subclass_of($className, Model::class)
                        ? new EloquentAttributeReader()
                        : new ReflectionPropertyReader(),
                );
            }

            return new UserEntityConfigs($configs);
        });

        $this->registerKeycloakClient();
        $this->registerCoreServices();
        $this->registerEvents();
    }

    public function boot(Router $router, AuthManager $auth): void
    {
        $this->publishes(
            [__DIR__ . '/../config/keycloak.php' => $this->app->configPath('keycloak.php')],
            'keycloak-config',
        );
        $this->publishesMigrations(
            [__DIR__ . '/../database/migrations' => $this->app->databasePath('migrations')],
            'keycloak-migrations',
        );

        $auth->extend(
            self::GUARD_DRIVER,
            function (Application $app, string $name, array $guardConfig) use ($auth): KeycloakGuard {
                $config = $app->make(BridgeConfig::class);
                $provider = $guardConfig['provider'] ?? null;
                $guard = new KeycloakGuard(
                    $app->make(JwtRequestAuthenticator::class),
                    $config->user,
                    $config->exposeInfrastructureFailureStatus,
                    $app->make(Request::class),
                    is_string($provider) ? $auth->createUserProvider($provider) : null,
                );
                if ($app instanceof Container) {
                    $app->refresh('request', $guard, 'setRequest');
                }

                return $guard;
            },
        );

        $router->aliasMiddleware(AuthenticateWithKeycloak::ALIAS, AuthenticateWithKeycloak::class);

        if ($this->app->runningInConsole()) {
            $this->commands([
                BootstrapCommand::class,
                CheckCommand::class,
                RefreshSigningKeysCommand::class,
                ExportUsersCommand::class,
                EventsReconcileCommand::class,
                EventsCatchUpCommand::class,
            ]);
        }

        $this->registerEventsRoute($router);
    }

    private function registerKeycloakClient(): void
    {
        $this->app->singleton(KeycloakHttpClientInterface::class, static function (
            Application $app,
        ): KeycloakHttpClientInterface {
            $config = $app->make(BridgeConfig::class);
            $keys = $config->signingKeys;

            return new KeycloakHttpClientFactory()->create(
                new KeycloakClientConfig(
                    $config->baseUrl,
                    $config->clientRealm,
                    $config->clientId,
                    $config->clientSecret,
                    $config->realmListTtl,
                    new SigningKeyCachePolicy(
                        $keys['ttl'],
                        $keys['refresh_interval'],
                        $keys['stale_grace'],
                        $keys['discovery_ttl'],
                        $keys['refresh_ahead_ratio'],
                        $keys['cold_start_wait_ms'],
                    ),
                ),
                self::httpClient($app, $config),
                self::httpService($app, RequestFactoryInterface::class),
                self::httpService($app, StreamFactoryInterface::class),
                $app->make(KeycloakCache::class)->pool(),
                $app->make(LoggerInterface::class),
            );
        });

        $this->app->singleton(KeycloakServiceInterface::class, static function (
            Application $app,
        ): KeycloakServiceInterface {
            $config = $app->make(BridgeConfig::class);
            $entities = $app->make(UserEntityConfigs::class)->all;
            $prefixer = $app->make(CallsignValuePrefixer::class);
            $mappers = [];
            $mapperClasses = array_unique(array_map(
                static fn(UserEntityConfig $entity): string => $entity->getMapper(),
                $entities,
            ));
            foreach ($mapperClasses as $mapperClass) {
                if ($mapperClass === LocalEntityMapper::class) {
                    $mappers[] = new LocalEntityMapper($entities, $config->clientId, $config->clientSecret, $prefixer);
                    continue;
                }

                $mapper = $app->make($mapperClass);
                if (!$mapper instanceof LocalKeycloakUserBridgeMapperInterface) {
                    throw new \InvalidArgumentException(sprintf(
                        'The mapper "%s" does not implement %s.',
                        $mapperClass,
                        LocalKeycloakUserBridgeMapperInterface::class,
                    ));
                }

                $mappers[] = new CallsignedLocalUserMapper($mapper, $prefixer);
            }

            return new KeycloakServiceFactory()->create(
                $app->make(KeycloakHttpClientInterface::class),
                $mappers,
                $app->make(LoggerInterface::class),
            );
        });

        foreach ([
            KeycloakUserManagementServiceInterface::class,
            KeycloakUserIdentifierAttributeServiceInterface::class,
            KeycloakJwtAcceptanceServiceInterface::class,
            KeycloakRealmServiceInterface::class,
        ] as $interface) {
            $this->app->alias(KeycloakServiceInterface::class, $interface);
        }
    }

    private function registerCoreServices(): void
    {
        $this->app->singleton(JwtRequestAuthenticator::class, static function (
            Application $app,
        ): JwtRequestAuthenticator {
            $config = $app->make(BridgeConfig::class);

            return new JwtRequestAuthenticator(
                $app->make(KeycloakJwtAcceptanceServiceInterface::class),
                $config->allowedIssuers,
                $config->allowedAudiences,
                $app->make(UserEntityConfigs::class)->all,
                $app->make(CallsignValuePrefixer::class),
                $app->make(LoggerInterface::class),
            );
        });

        $this->app->singleton(
            KeycloakBootstrapper::class,
            static fn(Application $app): KeycloakBootstrapper => new KeycloakBootstrapper(
                $app->make(KeycloakUserIdentifierAttributeServiceInterface::class),
                $app->make(UserEntityConfigs::class)->all,
            ),
        );

        $this->app->singleton(
            SigningKeyRefresher::class,
            static fn(Application $app): SigningKeyRefresher => new SigningKeyRefresher(
                $app->make(KeycloakHttpClientInterface::class),
                $app->make(BridgeConfig::class)->allowedIssuers,
            ),
        );
    }

    private function registerEvents(): void
    {
        $this->app->singleton(
            KeycloakEventHandler::class,
            static fn(Application $app): KeycloakEventHandler => new KeycloakEventHandler(
                $app->make(KeycloakCache::class)->pool(),
                new LaravelEventSink($app->make(Dispatcher::class)),
                $app->make(BridgeConfig::class)->dedupeTtl,
            ),
        );

        $this->app->singleton(WebhookRequestHandler::class, static function (Application $app): WebhookRequestHandler {
            $config = $app->make(BridgeConfig::class);

            return new WebhookRequestHandler(
                new WebhookSignatureVerifier(null, $config->eventTolerance),
                $config->eventSecrets,
                $app->make(KeycloakEventHandler::class),
                $app->make(LoggerInterface::class),
            );
        });

        $this->app->bindIf(
            LocalUserIteratorInterface::class,
            static fn(Application $app): LocalUserIteratorInterface => new EloquentLocalUserIterator(
                $app->make(UserEntityConfigs::class),
            ),
            shared: true,
        );

        $this->app->singleton(
            EventsReconciler::class,
            static fn(Application $app): EventsReconciler => new EventsReconciler(
                $app->make(KeycloakHttpClientInterface::class),
                $app->make(KeycloakEventHandler::class),
                $app->make(LocalUserIteratorInterface::class),
            ),
        );

        $this->app->bindIf(
            CatchUpCursorStoreInterface::class,
            static fn(Application $app): CatchUpCursorStoreInterface => new CacheCatchUpCursorStore(
                $app->make(KeycloakCache::class)->pool(),
            ),
            shared: true,
        );

        $this->app->singleton(EventsCatchUp::class, static function (Application $app): EventsCatchUp {
            $config = $app->make(BridgeConfig::class);
            if (
                !$config->catchUpEnabled
                || $config->catchUpClientId === null
                || $config->catchUpClientSecret === null
            ) {
                throw new \LogicException('keycloak.events.catch_up.enabled is false: the catch-up is not configured.');
            }

            $store = new KeycloakHttpClientFactory()->createEventStoreHttpClient(
                new KeycloakClientConfig(
                    $config->baseUrl,
                    $config->catchUpRealm,
                    $config->catchUpClientId,
                    $config->catchUpClientSecret,
                ),
                self::httpClient($app, $config),
                self::httpService($app, RequestFactoryInterface::class),
                self::httpService($app, StreamFactoryInterface::class),
                $app->make(KeycloakCache::class)->pool(),
            );

            return new EventsCatchUp(
                new KeycloakEventFeed($store, $config->catchUpOverlapMs),
                $app->make(CatchUpCursorStoreInterface::class),
                $app->make(KeycloakEventHandler::class),
            );
        });
    }

    /**
     * Reads the raw configuration, not BridgeConfig: boot() runs for every artisan command, and an application that
     * is not configured yet must still run them. When routes are cached, route:cache has already captured this one.
     */
    private function registerEventsRoute(Router $router): void
    {
        $config = $this->app->make(Repository::class);
        if (
            $config->get('keycloak.events.enabled') !== true
            || ($this->app instanceof CachesRoutes && $this->app->routesAreCached())
        ) {
            return;
        }

        $path = $config->get('keycloak.events.path', '/keycloak/events');
        $router->post(is_string($path) ? $path : '/keycloak/events', KeycloakEventWebhookController::class)
            ->name('keycloak.events');
    }

    private static function httpClient(ContainerContract $app, BridgeConfig $config): ClientInterface
    {
        if ($app->bound(ClientInterface::class)) {
            return $app->make(ClientInterface::class);
        }

        return new GuzzleClient([
            'timeout' => $config->httpTimeout,
            'connect_timeout' => $config->httpConnectTimeout,
        ]);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $interface
     *
     * @return T
     */
    private static function httpService(ContainerContract $app, string $interface): object
    {
        $service = $app->bound($interface) ? $app->make($interface) : new HttpFactory();
        if (!$service instanceof $interface) {
            throw new \LogicException(sprintf('The container binds %s to a %s.', $interface, get_debug_type($service)));
        }

        return $service;
    }
}
