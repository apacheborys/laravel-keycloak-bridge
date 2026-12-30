<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Unit;

use Apacheborys\LaravelKeycloakBridge\Settings;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\User;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * config/keycloak.php: the core's BridgeConfig under the "keycloak" key, and this bridge's two keys. The core's own
 * keys, defaults and messages are tested in keycloak-bridge-core.
 */
final class SettingsTest extends TestCase
{
    public function testReadsTheMinimalConfigurationWithTheDefaults(): void
    {
        $settings = Settings::fromArray(self::minimal());

        self::assertSame(Settings::USER_TOKEN, $settings->userMode);
        self::assertNull($settings->cacheStore);
        self::assertSame('keycloak', $settings->config->prefix);
        self::assertSame('laravel', $settings->config->callsign);
        self::assertSame(10.0, $settings->config->httpTimeout);
        self::assertSame(5.0, $settings->config->httpConnectTimeout);
    }

    public function testReadsTheProviderModeAndACacheStore(): void
    {
        $settings = Settings::fromArray([
            ...self::minimal(),
            'cache_store' => 'redis',
            'security' => [
                'allowed_issuers' => ['http://keycloak.test/realms/users'],
                'allowed_audiences' => ['api'],
                'user' => 'provider',
            ],
            'user_entities' => [User::class => ['realm' => 'users']],
        ]);

        self::assertSame(Settings::USER_PROVIDER, $settings->userMode);
        self::assertSame('redis', $settings->cacheStore);
        self::assertSame([User::class => ['realm' => 'users']], $settings->config->userEntities);
    }

    public function testABlankCacheStoreFromTheEnvironmentIsTheDefaultStore(): void
    {
        self::assertNull(Settings::fromArray([...self::minimal(), 'cache_store' => ''])->cacheStore);
    }

    public function testTheShippedFileIsValidOnceTheEnvironmentIsSet(): void
    {
        $file = require __DIR__ . '/../../config/keycloak.php';
        self::assertIsArray($file);
        $settings = Settings::fromArray(array_replace_recursive($file, self::minimal()));

        self::assertSame('laravel', $settings->config->callsign);
        self::assertSame([], $settings->config->eventSecrets);
    }

    /**
     * `config:cache` writes the configuration with var_export(): the file must hold only scalars and arrays.
     */
    public function testTheShippedFileCanBeCached(): void
    {
        $file = require __DIR__ . '/../../config/keycloak.php';

        self::assertSame($file, eval('return ' . var_export($file, true) . ';'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalid(): iterable
    {
        $security = ['allowed_issuers' => ['i'], 'allowed_audiences' => ['a']];

        yield 'a core key, named under keycloak' => [
            ['base_url' => null],
            'keycloak.base_url must be a non-blank string.',
        ];
        yield 'a blank cache store' => [
            ['cache_store' => '  '],
            'keycloak.cache_store must be a non-blank string or null.',
        ];
        yield 'a cache store that is not a string' => [
            ['cache_store' => 5],
            'keycloak.cache_store must be a non-blank string or null.',
        ];
        yield 'an unknown user mode' => [
            ['security' => ['user' => 'session'] + $security],
            'keycloak.security.user must be "token" or "provider", "session" given.',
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

        Settings::fromArray([...self::minimal(), ...$override]);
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
