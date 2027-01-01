<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge;

use Apacheborys\KeycloakBridgeCore\Assembly\BridgeServices;
use Apacheborys\KeycloakBridgeCore\Bootstrap\KeycloakBootstrapper;
use Apacheborys\KeycloakBridgeCore\Callsign\CallsignValuePrefixer;
use Apacheborys\KeycloakBridgeCore\Config\BridgeConfig;
use Apacheborys\KeycloakBridgeCore\Config\ReflectionPropertyReader;
use Apacheborys\KeycloakBridgeCore\Events\CacheCatchUpCursorStore;
use Apacheborys\KeycloakBridgeCore\Events\CacheJobStatusStore;
use Apacheborys\KeycloakBridgeCore\Events\CatchUpCursorStoreInterface;
use Apacheborys\KeycloakBridgeCore\Events\EventsCatchUp;
use Apacheborys\KeycloakBridgeCore\Events\EventsReconciler;
use Apacheborys\KeycloakBridgeCore\Events\JobLockInterface;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Events\JobStatusStoreInterface;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakEventHandler;
use Apacheborys\KeycloakBridgeCore\Events\LocalUserIteratorInterface;
use Apacheborys\KeycloakBridgeCore\Events\WebhookRequestHandler;
use Apacheborys\KeycloakBridgeCore\Jwt\JwtRequestAuthenticator;
use Apacheborys\KeycloakBridgeCore\Migration\DropLocalPasswordHash;
use Apacheborys\KeycloakBridgeCore\Migration\LegacyCredentialReport;
use Apacheborys\KeycloakBridgeCore\Migration\LocalPasswordHashesInterface;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationUserSourceInterface;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwarder;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwardStoreInterface;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordSealer;
use Apacheborys\KeycloakBridgeCore\Migration\UserMigrator;
use Apacheborys\KeycloakBridgeCore\SigningKeys\SigningKeyRefresher;
use Apacheborys\KeycloakPhpClient\Event\UserPasswordChanged;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakRealmServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserIdentifierAttributeServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserManagementServiceInterface;
use Apacheborys\LaravelKeycloakBridge\Auth\KeycloakGuard;
use Apacheborys\LaravelKeycloakBridge\Console\BootstrapCommand;
use Apacheborys\LaravelKeycloakBridge\Console\CheckCommand;
use Apacheborys\LaravelKeycloakBridge\Console\EventsCatchUpCommand;
use Apacheborys\LaravelKeycloakBridge\Console\EventsReconcileCommand;
use Apacheborys\LaravelKeycloakBridge\Console\EventsStatusCommand;
use Apacheborys\LaravelKeycloakBridge\Console\ExportUsersCommand;
use Apacheborys\LaravelKeycloakBridge\Console\ForwardPasswordsCommand;
use Apacheborys\LaravelKeycloakBridge\Console\LegacyReportCommand;
use Apacheborys\LaravelKeycloakBridge\Console\MigrateUsersCommand;
use Apacheborys\LaravelKeycloakBridge\Console\MigrationPreflightCommand;
use Apacheborys\LaravelKeycloakBridge\Console\RefreshSigningKeysCommand;
use Apacheborys\LaravelKeycloakBridge\Eloquent\EloquentAttributeReader;
use Apacheborys\LaravelKeycloakBridge\Eloquent\EloquentLocalUserIterator;
use Apacheborys\LaravelKeycloakBridge\Events\LaravelEventSink;
use Apacheborys\LaravelKeycloakBridge\Events\LaravelJobLock;
use Apacheborys\LaravelKeycloakBridge\Http\AuthenticateWithKeycloak;
use Apacheborys\LaravelKeycloakBridge\Http\KeycloakEventWebhookController;
use Apacheborys\LaravelKeycloakBridge\Migration\DatabasePasswordForwardStore;
use Apacheborys\LaravelKeycloakBridge\Migration\EloquentLocalPasswordHashes;
use Apacheborys\LaravelKeycloakBridge\Migration\EloquentMigrationUserSource;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Auth\AuthManager;
use Illuminate\Cache\CacheManager;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container as ContainerContract;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Database\DatabaseManager;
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
 * Registers the bridge (TDD-005 §4.5). The core's BridgeServices builds the client and the core services, as in the
 * Yii3 bridge (keycloak-cluster TASK-081); this provider gives it Laravel's objects and exposes each service as a
 * lazy singleton. A wrong configuration fails at the first use, with the core's or the client's message, and
 * `keycloak:check` finds it at deploy time. Nothing here reads env(), so `config:cache` works.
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
        $this->mergeConfigFrom(__DIR__ . '/../config/keycloak.php', Settings::CONFIG);

        $this->app->singleton(Settings::class, static function (Application $app): Settings {
            $config = $app->make(Repository::class)->get(Settings::CONFIG, []);

            return Settings::fromArray(is_array($config) ? $config : []);
        });
        $this->app->singleton(
            BridgeConfig::class,
            static fn(Application $app): BridgeConfig => $app->make(Settings::class)->config,
        );

        $this->app->singleton(KeycloakCache::class, static function (Application $app): KeycloakCache {
            $cache = $app->make(CacheManager::class);
            $store = $app->make(Settings::class)->cacheStore ?? $cache->getDefaultDriver();
            $driver = $app->make(Repository::class)->get('cache.stores.' . $store . '.driver');

            return new KeycloakCache($store, is_string($driver) ? $driver : '', $cache->store($store));
        });

        $this->app->singleton(BridgeServices::class, static function (Application $app): BridgeServices {
            $config = $app->make(BridgeConfig::class);

            return new BridgeServices(
                $config,
                self::httpClient($app, $config),
                self::httpService($app, RequestFactoryInterface::class),
                self::httpService($app, StreamFactoryInterface::class),
                $app->make(KeycloakCache::class)->store(),
                new LaravelEventSink($app->make(Dispatcher::class)),
                $app->make(LoggerInterface::class),
                static function (string $mapperClass) use ($app): object {
                    $mapper = $app->make($mapperClass);

                    // The core refuses an object that is not a mapper, naming the class.
                    return is_object($mapper) ? $mapper : new \stdClass();
                },
                static fn(string $className): EloquentAttributeReader|ReflectionPropertyReader
                    => is_subclass_of($className, Model::class)
                        ? new EloquentAttributeReader()
                        : new ReflectionPropertyReader(),
            );
        });

        $this->app->singleton(
            UserEntityConfigs::class,
            static fn(Application $app): UserEntityConfigs => new UserEntityConfigs(
                $app->make(BridgeServices::class)->userEntities(),
            ),
        );

        $this->registerServices();
        $this->registerEvents();
        $this->registerMigration();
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
                $settings = $app->make(Settings::class);
                $provider = $guardConfig['provider'] ?? null;
                $guard = new KeycloakGuard(
                    $app->make(JwtRequestAuthenticator::class),
                    $settings->userMode,
                    $settings->config->exposeInfrastructureFailureStatus,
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
                MigrateUsersCommand::class,
                MigrationPreflightCommand::class,
                LegacyReportCommand::class,
                ForwardPasswordsCommand::class,
                EventsReconcileCommand::class,
                EventsCatchUpCommand::class,
                EventsStatusCommand::class,
            ]);
        }

        $this->registerEventsRoute($router);

        $app = $this->app;
        $app->make(Dispatcher::class)->listen(
            UserPasswordChanged::class,
            static function (UserPasswordChanged $event) use ($app): void {
                $app->make(DropLocalPasswordHash::class)($event);
            },
        );
    }

    private function registerServices(): void
    {
        $services = [
            CallsignValuePrefixer::class => static fn(BridgeServices $s): object => $s->callsignPrefixer(),
            KeycloakHttpClientInterface::class => static fn(BridgeServices $s): object => $s->keycloakHttpClient(),
            KeycloakServiceInterface::class => static fn(BridgeServices $s): object => $s->keycloakService(),
            SigningKeyRefresher::class => static fn(BridgeServices $s): object => $s->signingKeyRefresher(),
            KeycloakEventHandler::class => static fn(BridgeServices $s): object => $s->eventHandler(),
            WebhookRequestHandler::class => static fn(BridgeServices $s): object => $s->webhookRequestHandler(),
        ];
        foreach ($services as $id => $build) {
            $this->app->singleton(
                $id,
                static fn(Application $app): object => $build($app->make(BridgeServices::class)),
            );
        }

        // From the container's client interfaces, not BridgeServices' own: an app (or a test) that rebinds one of
        // them, as Laravel apps do, still reaches the guard and the bootstrap.
        $this->app->singleton(JwtRequestAuthenticator::class, static function (
            Application $app,
        ): JwtRequestAuthenticator {
            $services = $app->make(BridgeServices::class);

            return new JwtRequestAuthenticator(
                $app->make(KeycloakJwtAcceptanceServiceInterface::class),
                $services->config()->allowedIssuers,
                $services->config()->allowedAudiences,
                $services->userEntities(),
                $services->callsignPrefixer(),
                $app->make(LoggerInterface::class),
            );
        });
        $this->app->singleton(
            KeycloakBootstrapper::class,
            static fn(Application $app): KeycloakBootstrapper => new KeycloakBootstrapper(
                $app->make(KeycloakUserIdentifierAttributeServiceInterface::class),
                $app->make(BridgeServices::class)->userEntities(),
            ),
        );

        foreach ([
            KeycloakUserManagementServiceInterface::class,
            KeycloakUserIdentifierAttributeServiceInterface::class,
            KeycloakJwtAcceptanceServiceInterface::class,
            KeycloakRealmServiceInterface::class,
        ] as $interface) {
            $this->app->alias(KeycloakServiceInterface::class, $interface);
        }
    }

    /**
     * The app's local users and catch-up cursor store, unless it binds its own.
     */
    private function registerEvents(): void
    {
        $this->app->bindIf(
            LocalUserIteratorInterface::class,
            static fn(Application $app): LocalUserIteratorInterface => new EloquentLocalUserIterator(
                $app->make(UserEntityConfigs::class),
            ),
            shared: true,
        );

        $this->app->singleton(
            EventsReconciler::class,
            static fn(Application $app): EventsReconciler => $app->make(BridgeServices::class)->reconciler(
                $app->make(LocalUserIteratorInterface::class),
            ),
        );

        $this->app->bindIf(
            CatchUpCursorStoreInterface::class,
            static fn(Application $app): CatchUpCursorStoreInterface => new CacheCatchUpCursorStore(
                $app->make(BridgeServices::class)->cachePool(),
            ),
            shared: true,
        );

        $this->app->bindIf(
            JobStatusStoreInterface::class,
            static fn(Application $app): JobStatusStoreInterface => new CacheJobStatusStore(
                $app->make(BridgeServices::class)->cachePool(),
            ),
            shared: true,
        );

        $this->app->singleton(
            JobRunner::class,
            static fn(Application $app): JobRunner => $app->make(BridgeServices::class)->jobRunner(
                self::jobLock($app),
                $app->make(JobStatusStoreInterface::class),
            ),
        );

        $this->app->singleton(
            EventsCatchUp::class,
            static fn(Application $app): EventsCatchUp => $app->make(BridgeServices::class)->catchUp(
                $app->make(CatchUpCursorStoreInterface::class),
            ),
        );
    }

    /**
     * Moving the app's users into Keycloak and forwarding the passwords it changes (keycloak-cluster TDD-010). The
     * source, the store and the hashes are the app's if it binds its own.
     */
    private function registerMigration(): void
    {
        $this->app->bindIf(
            MigrationUserSourceInterface::class,
            static fn(): MigrationUserSourceInterface => new EloquentMigrationUserSource(),
            shared: true,
        );
        $this->app->bindIf(
            LocalPasswordHashesInterface::class,
            static fn(Application $app): LocalPasswordHashesInterface => new EloquentLocalPasswordHashes(
                $app->make(UserEntityConfigs::class),
            ),
            shared: true,
        );
        $this->app->bindIf(
            PasswordForwardStoreInterface::class,
            static function (Application $app): PasswordForwardStoreInterface {
                $settings = $app->make(Settings::class)->migration;
                $secret = $settings->secret ?? $app->make(Repository::class)->get('app.key');
                if (!is_string($secret) || strlen($secret) < 16) {
                    throw new \InvalidArgumentException(
                        'keycloak.migration.forward.secret, or app.key when it is null, must be at least 16 bytes '
                        . 'long.',
                    );
                }

                return new DatabasePasswordForwardStore(
                    $app->make(DatabaseManager::class)->connection($settings->connection),
                    new PasswordSealer($secret),
                    $settings->table,
                    $app->make(LoggerInterface::class),
                );
            },
            shared: true,
        );

        $this->app->singleton(UserMigrator::class, static fn(Application $app): UserMigrator => $app
            ->make(BridgeServices::class)
            ->userMigrator(
                $app->make(MigrationUserSourceInterface::class),
                self::jobLock($app),
                $app->make(Settings::class)->migration->lockTtl,
                $app->make(JobStatusStoreInterface::class),
            ));
        $this->app->singleton(
            PasswordForwarder::class,
            static fn(Application $app): PasswordForwarder => $app->make(BridgeServices::class)->passwordForwarder(
                $app->make(PasswordForwardStoreInterface::class),
            ),
        );
        $this->app->singleton(
            LegacyCredentialReport::class,
            static fn(Application $app): LegacyCredentialReport => $app
                ->make(BridgeServices::class)
                ->legacyCredentialReport($app->make(MigrationUserSourceInterface::class)),
        );
        // Every Keycloak password change empties the user's local hash (ADR 0020): every login goes through Keycloak.
        $this->app->singleton(
            DropLocalPasswordHash::class,
            static fn(Application $app): DropLocalPasswordHash => new DropLocalPasswordHash(
                $app->make(LocalPasswordHashesInterface::class),
                $app->make(LoggerInterface::class),
            ),
        );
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

    /**
     * The app's JobLockInterface if it binds one, else a lock on the bridge's store when it has locks (database,
     * file, redis, memcached, dynamodb, array within one process), else none.
     */
    private static function jobLock(Application $app): ?JobLockInterface
    {
        if ($app->bound(JobLockInterface::class)) {
            return $app->make(JobLockInterface::class);
        }

        $store = $app->make(KeycloakCache::class)->store()->getStore();

        return $store instanceof LockProvider ? new LaravelJobLock($store) : null;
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
