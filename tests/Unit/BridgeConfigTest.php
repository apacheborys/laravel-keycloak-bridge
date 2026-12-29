<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Unit;

use Apacheborys\LaravelKeycloakBridge\Config\BridgeConfig;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\Profile;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\User;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * config/keycloak.php into a typed value object, with errors that name the key.
 */
final class BridgeConfigTest extends TestCase
{
    public function testReadsTheMinimalConfigurationWithTheDefaults(): void
    {
        $config = BridgeConfig::fromArray(self::minimal());

        self::assertSame('http://keycloak.test', $config->baseUrl);
        self::assertSame('laravel', $config->callsign);
        self::assertNull($config->cacheStore);
        self::assertSame(10.0, $config->httpTimeout);
        self::assertSame(5.0, $config->httpConnectTimeout);
        self::assertSame(3600, $config->realmListTtl);
        self::assertSame([
            'ttl' => 600,
            'refresh_interval' => 30,
            'stale_grace' => 3600,
            'discovery_ttl' => 3600,
            'refresh_ahead_ratio' => 0.2,
            'cold_start_wait_ms' => 1000,
        ], $config->signingKeys);
        self::assertTrue($config->exposeInfrastructureFailureStatus);
        self::assertSame(BridgeConfig::USER_TOKEN, $config->user);
        self::assertSame([], $config->userEntities);
        self::assertFalse($config->eventsEnabled);
        self::assertSame('/keycloak/events', $config->eventsPath);
        self::assertSame([], $config->eventSecrets);
        self::assertSame(300, $config->eventTolerance);
        self::assertSame(345_600, $config->dedupeTtl);
        self::assertFalse($config->catchUpEnabled);
        self::assertSame('users', $config->catchUpRealm);
        self::assertNull($config->catchUpClientId);
        self::assertSame(60_000, $config->catchUpOverlapMs);
        self::assertSame('users', $config->reconcileRealm);
    }

    public function testTheShippedFileIsValidOnceTheEnvironmentIsSet(): void
    {
        $file = require __DIR__ . '/../../config/keycloak.php';
        self::assertIsArray($file);
        $config = BridgeConfig::fromArray(array_replace_recursive($file, self::minimal()));

        self::assertSame('laravel', $config->callsign);
        self::assertSame([], $config->eventSecrets);
    }

    /**
     * `config:cache` writes the configuration with var_export(): the file must hold only scalars and arrays.
     */
    public function testTheShippedFileCanBeCached(): void
    {
        $file = require __DIR__ . '/../../config/keycloak.php';

        self::assertSame($file, eval('return ' . var_export($file, true) . ';'));
    }

    public function testReadsStringNumbersFromTheEnvironment(): void
    {
        $config = BridgeConfig::fromArray([
            ...self::minimal(),
            'realm_list_ttl' => '60',
            'http' => ['timeout' => '2.5', 'connect_timeout' => 1],
            'cache_store' => '',
            'user_entities' => [User::class => ['realm' => 'users']],
        ]);

        self::assertSame(60, $config->realmListTtl);
        self::assertSame(2.5, $config->httpTimeout);
        self::assertSame(1.0, $config->httpConnectTimeout);
        self::assertNull($config->cacheStore);
        self::assertSame([User::class => ['realm' => 'users']], $config->userEntities);
    }

    public function testKeepsEveryListItemAndModel(): void
    {
        $config = BridgeConfig::fromArray([
            ...self::minimal(),
            'security' => ['allowed_issuers' => ['i1', 'i2'], 'allowed_audiences' => ['a']],
            'user_entities' => [User::class => ['realm' => 'users'], Profile::class => []],
        ]);

        self::assertSame(['i1', 'i2'], $config->allowedIssuers);
        self::assertCount(2, $config->userEntities);
    }

    public function testTheCatchUpTakesItsOwnRealmAndClient(): void
    {
        $config = BridgeConfig::fromArray([...self::minimal(), 'events' => [
            'catch_up' => ['enabled' => true, 'realm' => 'other', 'client_id' => 'reader', 'client_secret' => 's'],
            'reconcile' => ['realm' => 'third'],
        ]]);

        self::assertSame('other', $config->catchUpRealm);
        self::assertSame('reader', $config->catchUpClientId);
        self::assertSame('s', $config->catchUpClientSecret);
        self::assertSame('third', $config->reconcileRealm);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalid(): iterable
    {
        $security = ['allowed_issuers' => ['i'], 'allowed_audiences' => ['a']];
        $whole = 'keycloak.realm_list_ttl must be a whole number.';

        yield 'no base URL' => [['base_url' => null], 'keycloak.base_url must be a non-blank string.'];
        yield 'a blank secret' => [['client_secret' => '  '], 'keycloak.client_secret must be a non-blank string.'];
        yield 'a blank cache store' => [
            ['cache_store' => '  '],
            'keycloak.cache_store must be a non-blank string or null.',
        ];
        yield 'a cache store that is not a string' => [
            ['cache_store' => 5],
            'keycloak.cache_store must be a non-blank string or null.',
        ];
        yield 'a TTL with a line break' => [['realm_list_ttl' => "60\n"], $whole];
        yield 'a TTL that is not whole' => [['realm_list_ttl' => '1.5'], $whole];
        yield 'a timeout that is not a number' => [
            ['http' => ['timeout' => 'soon']],
            'keycloak.http.timeout must be a number.',
        ];
        yield 'an issuer list that is not a list' => [
            ['security' => ['allowed_issuers' => 'x'] + $security],
            'keycloak.security.allowed_issuers must be a list of non-blank strings.',
        ];
        yield 'an unset issuer' => [
            ['security' => ['allowed_issuers' => [null]] + $security],
            'keycloak.security.allowed_issuers must be a list of non-blank strings.',
        ];
        yield 'a blank issuer' => [
            ['security' => ['allowed_issuers' => ['  ']] + $security],
            'keycloak.security.allowed_issuers must be a list of non-blank strings.',
        ];
        yield 'no audience' => [
            ['security' => ['allowed_audiences' => []] + $security],
            'keycloak.security.allowed_audiences must list at least one value.',
        ];
        yield 'an unknown user mode' => [
            ['security' => ['user' => 'session'] + $security],
            'keycloak.security.user must be "token" or "provider", "session" given.',
        ];
        yield 'a flag that is not a boolean' => [
            ['security' => ['expose_infrastructure_failure_status' => 'yes'] + $security],
            'keycloak.security.expose_infrastructure_failure_status must be true or false.',
        ];
        yield 'user entities that are not a map' => [
            ['user_entities' => 'App\User'],
            'keycloak.user_entities must map model classes to their configuration.',
        ];
        yield 'a model that does not exist' => [
            ['user_entities' => ['App\Missing' => []]],
            'keycloak.user_entities names a class that does not exist: "App\Missing".',
        ];
        yield 'a model configuration that is not an array' => [
            ['user_entities' => [User::class => 'users']],
            'keycloak.user_entities.' . User::class . ' must be an array.',
        ];
        yield 'events without a secret' => [
            ['events' => ['enabled' => true, 'secrets' => []]],
            'keycloak.events.secrets must list at least one value.',
        ];
        yield 'a catch-up without a client' => [
            ['events' => ['catch_up' => ['enabled' => true]]],
            'keycloak.events.catch_up.client_id must be a non-blank string.',
        ];
    }

    /**
     * @param array<string, mixed> $override
     */
    #[DataProvider('invalid')]
    public function testNamesTheKeyOfAnInvalidValue(array $override, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        BridgeConfig::fromArray([...self::minimal(), ...$override]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function minimal(): array
    {
        return [
            'base_url' => 'http://keycloak.test',
            'client_realm' => 'users',
            'client_id' => 'laravel-client',
            'client_secret' => 'secret',
            'callsign' => 'laravel',
            'security' => ['allowed_issuers' => ['http://keycloak.test/realms/users'], 'allowed_audiences' => ['api']],
        ];
    }
}
