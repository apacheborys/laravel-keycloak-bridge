<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Feature;

use Apacheborys\KeycloakBridgeCore\Assembly\BridgeServices;
use Apacheborys\KeycloakBridgeCore\Bootstrap\KeycloakBootstrapper;
use Apacheborys\KeycloakBridgeCore\Callsign\CallsignValuePrefixer;
use Apacheborys\KeycloakBridgeCore\Config\BridgeConfig;
use Apacheborys\KeycloakBridgeCore\Events\CatchUpCursorStoreInterface;
use Apacheborys\KeycloakBridgeCore\Events\EventsCatchUp;
use Apacheborys\KeycloakBridgeCore\Events\EventsReconciler;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakEventHandler;
use Apacheborys\KeycloakBridgeCore\Events\LocalUserIteratorInterface;
use Apacheborys\KeycloakBridgeCore\Events\WebhookRequestHandler;
use Apacheborys\KeycloakBridgeCore\Jwt\JwtRequestAuthenticator;
use Apacheborys\KeycloakBridgeCore\SigningKeys\SigningKeyRefresher;
use Apacheborys\KeycloakPhpClient\Cache\SimpleCachePool;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Mapper\LocalKeycloakUserBridgeMapperInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakRealmServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserIdentifierAttributeServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserManagementServiceInterface;
use Apacheborys\LaravelKeycloakBridge\KeycloakCache;
use Apacheborys\LaravelKeycloakBridge\KeycloakServiceProvider;
use Apacheborys\LaravelKeycloakBridge\Settings;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\User;
use Apacheborys\LaravelKeycloakBridge\Tests\TestCase;
use Apacheborys\LaravelKeycloakBridge\UserEntityConfigs;
use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use stdClass;

/**
 * The container wiring of KeycloakServiceProvider (TDD-005 §4.5).
 */
final class ServiceProviderTest extends TestCase
{
    public function testTheClientInterfacesAreOneService(): void
    {
        $service = $this->app?->make(KeycloakServiceInterface::class);

        foreach ([
            KeycloakUserManagementServiceInterface::class,
            KeycloakUserIdentifierAttributeServiceInterface::class,
            KeycloakJwtAcceptanceServiceInterface::class,
            KeycloakRealmServiceInterface::class,
        ] as $interface) {
            self::assertSame($service, $this->app?->make($interface), $interface);
        }
    }

    public function testBuildsItsOwnHttpClientWhenTheApplicationHasNone(): void
    {
        $this->app?->offsetUnset(ClientInterface::class);

        $client = $this->app?->make(KeycloakHttpClientInterface::class);

        self::assertInstanceOf(KeycloakHttpClientInterface::class, $client);
    }

    public function testRefusesAFactoryBindingOfTheWrongType(): void
    {
        $this->app?->instance(RequestFactoryInterface::class, new stdClass());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The container binds ' . RequestFactoryInterface::class . ' to a stdClass.');

        $this->app?->make(KeycloakHttpClientInterface::class);
    }

    public function testWrapsACustomMapper(): void
    {
        $this->app?->instance('test.mapper', self::createStub(LocalKeycloakUserBridgeMapperInterface::class));
        $this->app?->make(Repository::class)->set('keycloak.user_entities', [
            User::class => ['realm' => 'users', 'mapper' => 'test.mapper'],
        ]);

        self::assertInstanceOf(KeycloakServiceInterface::class, $this->app?->make(KeycloakServiceInterface::class));
    }

    public function testRefusesAMapperOfTheWrongType(): void
    {
        $this->app?->instance('test.mapper', new stdClass());
        $this->app?->make(Repository::class)->set('keycloak.user_entities', [
            User::class => ['realm' => 'users', 'mapper' => 'test.mapper'],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The mapper "test.mapper" does not implement');

        $this->app?->make(KeycloakServiceInterface::class);
    }

    public function testTheCatchUpNeedsToBeEnabled(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('keycloak.events.catch_up.enabled is false');

        $this->app?->make(EventsCatchUp::class);
    }

    public function testTheEventsRouteIsOffByDefault(): void
    {
        $this->postJson('/keycloak/events', [])->assertNotFound();
    }

    public function testTheEventsRouteTakesTheConfiguredPath(): void
    {
        $this->app?->make(Repository::class)->set('keycloak.events.enabled', true);
        $this->app?->make(Repository::class)->set('keycloak.events.path', '/hooks/keycloak');
        $app = $this->app;
        self::assertNotNull($app);
        $router = $app->make(Router::class);
        $router->setRoutes(new RouteCollection());
        new KeycloakServiceProvider($app)->boot($router, $app->make(AuthManager::class));

        $routes = $router->getRoutes();
        $routes->refreshNameLookups();

        self::assertSame('hooks/keycloak', $routes->getByName('keycloak.events')?->uri());
    }

    /**
     * Every container entry of 0.1 stays, so apps that inject them keep working (TASK-081).
     *
     * @return iterable<string, array{class-string}>
     */
    public static function entries(): iterable
    {
        foreach ([
            BridgeConfig::class,
            Settings::class,
            KeycloakCache::class,
            CallsignValuePrefixer::class,
            UserEntityConfigs::class,
            KeycloakHttpClientInterface::class,
            KeycloakServiceInterface::class,
            JwtRequestAuthenticator::class,
            KeycloakBootstrapper::class,
            SigningKeyRefresher::class,
            KeycloakEventHandler::class,
            WebhookRequestHandler::class,
            LocalUserIteratorInterface::class,
            EventsReconciler::class,
            CatchUpCursorStoreInterface::class,
        ] as $id) {
            yield $id => [$id];
        }
    }

    /**
     * @param class-string $id
     */
    #[DataProvider('entries')]
    public function testEveryContainerEntryResolves(string $id): void
    {
        $this->app?->make(Repository::class)->set('keycloak.events.secrets', ['s']);

        self::assertInstanceOf($id, $this->app?->make($id));
    }

    public function testTheCoreAssemblyBuildsTheServicesOnTheConfiguredStore(): void
    {
        $app = $this->app;
        self::assertNotNull($app);
        $services = $app->make(BridgeServices::class);
        self::assertInstanceOf(BridgeServices::class, $services);

        self::assertSame($services->keycloakHttpClient(), $app->make(KeycloakHttpClientInterface::class));
        self::assertSame($services->keycloakService(), $app->make(KeycloakServiceInterface::class));
        self::assertSame($services->config(), $app->make(BridgeConfig::class));
        // The PSR-16 store is the core's pool, through the client's SimpleCachePool: no symfony/cache.
        self::assertInstanceOf(SimpleCachePool::class, $services->cachePool());
        $item = $services->cachePool()->getItem('keycloak.check')->set('stored');
        $services->cachePool()->save($item);
        $cache = $app->make(KeycloakCache::class);
        self::assertInstanceOf(KeycloakCache::class, $cache);
        self::assertSame('stored', $cache->store()->get('keycloak.check'));
    }

    public function testUsesTheConfiguredCacheStore(): void
    {
        $this->app?->make(Repository::class)->set('keycloak.cache_store', 'file');
        $cache = $this->app?->make(KeycloakCache::class);

        self::assertInstanceOf(KeycloakCache::class, $cache);
        self::assertSame('file', $cache->storeName());
        self::assertTrue($cache->isShared());
    }

    public function testTheDefaultArrayStoreIsNotShared(): void
    {
        $cache = $this->app?->make(KeycloakCache::class);

        self::assertInstanceOf(KeycloakCache::class, $cache);
        self::assertSame('array', $cache->storeName());
        self::assertFalse($cache->isShared());
    }
}
