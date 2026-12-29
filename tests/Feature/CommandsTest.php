<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Feature;

use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\EnsureUserIdentifierAttributeDto;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserIdentifierAttributeServiceInterface;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\Profile;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\User;
use Apacheborys\LaravelKeycloakBridge\Tests\Support\FakeKeycloak;
use Apacheborys\LaravelKeycloakBridge\Tests\TestCase;
use ArrayObject;
use Illuminate\Contracts\Config\Repository;
use RuntimeException;

/**
 * keycloak:bootstrap, keycloak:check and keycloak:signing-keys:refresh (TDD-005 §4.5.4), with the bundle's output.
 */
final class CommandsTest extends TestCase
{
    public function testBootstrapsTheConfiguredModels(): void
    {
        $realms = new ArrayObject();
        $this->app?->instance(KeycloakUserIdentifierAttributeServiceInterface::class, self::attributeService($realms));

        $this->command('keycloak:bootstrap')
            ->expectsOutputToContain('OK     ' . User::class)
            ->assertExitCode(0);

        self::assertSame(['users'], $realms->getArrayCopy());
    }

    public function testBootstrapReportsAFailure(): void
    {
        $this->app?->instance(
            KeycloakUserIdentifierAttributeServiceInterface::class,
            self::attributeService(new ArrayObject(), new RuntimeException('Keycloak said no')),
        );

        $this->command('keycloak:bootstrap', ['--model' => [User::class]])
            ->expectsOutputToContain('FAILED ' . User::class . ': Keycloak said no')
            ->assertExitCode(1);
    }

    public function testBootstrapRefusesAnUnknownModel(): void
    {
        $this->command('keycloak:bootstrap', ['--model' => [Profile::class]])
            ->expectsOutputToContain(
                'Not configured in keycloak.user_entities: ' . Profile::class . '. Configured: ' . User::class . '.',
            )
            ->doesntExpectOutputToContain('FAILED')
            ->assertExitCode(1);
    }

    public function testBootstrapsARequestedModelOnce(): void
    {
        $realms = new ArrayObject();
        $this->app?->instance(KeycloakUserIdentifierAttributeServiceInterface::class, self::attributeService($realms));

        $this->command('keycloak:bootstrap', ['--model' => [' \\' . User::class . ' ', User::class, '']])
            ->expectsOutputToContain('OK     ' . User::class)
            ->assertExitCode(0);

        self::assertSame(['users'], $realms->getArrayCopy());
    }

    public function testBootstrapRefusesAnEmptyConfiguration(): void
    {
        $this->app?->make(Repository::class)->set('keycloak.user_entities', []);

        $this->command('keycloak:bootstrap')
            ->expectsOutputToContain('No model to bootstrap: keycloak.user_entities is empty.')
            ->assertExitCode(1);
    }

    public function testRefreshesTheSigningKeysOfTheAllowedRealms(): void
    {
        $this->keycloak->onJson('GET', '/realms/second/.well-known/openid-configuration', [
            'issuer' => FakeKeycloak::BASE_URL . '/realms/second',
            'jwks_uri' => FakeKeycloak::ISSUER . '/protocol/openid-connect/certs',
        ]);
        $this->app?->make(Repository::class)->set('keycloak.security.allowed_issuers', [
            FakeKeycloak::ISSUER,
            FakeKeycloak::BASE_URL . '/realms/second',
        ]);

        $this->command('keycloak:signing-keys:refresh')
            ->expectsOutputToContain(
                'The cache store "array" is not shared between processes: this refresh does not reach the web '
                . 'processes.',
            )
            ->expectsOutputToContain('OK     users')
            ->expectsOutputToContain('OK     second')
            ->assertExitCode(0);
        $certs = $this->keycloak->requestsTo('GET', '/realms/users/protocol/openid-connect/certs');
        self::assertCount(2, $certs, 'both realms name these keys');
    }

    public function testARefreshThatFailsExitsWithOne(): void
    {
        $this->keycloak->failWith('GET', '/realms/users/.well-known/openid-configuration', 503);

        $this->command('keycloak:signing-keys:refresh', ['--realm' => ['users']])
            ->expectsOutputToContain('FAILED users: ')
            ->assertExitCode(1);
    }

    public function testRefreshNeedsARealm(): void
    {
        $this->app?->make(Repository::class)->set('keycloak.security.allowed_issuers', ['https://not-keycloak.test/']);

        $this->command('keycloak:signing-keys:refresh')
            ->expectsOutputToContain('No realm to refresh')
            ->assertExitCode(1);
    }

    public function testCheckPassesAWorkingConfiguration(): void
    {
        self::user();

        $this->command('keycloak:check')
            ->expectsOutputToContain('OK     configuration')
            ->expectsOutputToContain('OK     ' . User::class)
            ->expectsOutputToContain('OK     client credentials (laravel-client in realm users)')
            ->expectsOutputToContain('WARNING cache store "array" keeps nothing between processes')
            ->assertExitCode(0);
    }

    public function testCheckSkipsAModelWithoutRows(): void
    {
        $this->command('keycloak:check')
            ->expectsOutputToContain('SKIPPED ' . User::class . ': no row to read the mapped properties from')
            ->assertExitCode(0);
    }

    public function testCheckFindsAMappedPropertyTheModelDoesNotHave(): void
    {
        self::user();
        $this->app?->make(Repository::class)->set('keycloak.user_entities', [
            User::class => ['realm' => 'users', 'attributes_map' => [['property' => 'id'], ['property' => 'nickname']]],
        ]);

        $this->command('keycloak:check')
            ->expectsOutputToContain(
                'FAILED ' . User::class . ': Configured attribute property "nickname" was not found',
            )
            ->assertExitCode(1);
    }

    public function testCheckFindsWrongClientCredentials(): void
    {
        $this->keycloak->failWith(
            'POST',
            '/realms/users/protocol/openid-connect/token',
            401,
            '{"error":"unauthorized_client"}',
        );

        $this->command('keycloak:check')
            ->expectsOutputToContain('FAILED client credentials: ')
            ->assertExitCode(1);
    }

    public function testCheckFindsABrokenConfiguration(): void
    {
        $this->app?->make(Repository::class)->set('keycloak.base_url', null);

        $this->command('keycloak:check')
            ->expectsOutputToContain('FAILED configuration: keycloak.base_url')
            ->assertExitCode(1);
    }

    /**
     * @param ArrayObject<int, string> $realms
     */
    private static function attributeService(
        ArrayObject $realms,
        ?RuntimeException $failure = null,
    ): KeycloakUserIdentifierAttributeServiceInterface {
        return new readonly class ($realms, $failure) implements KeycloakUserIdentifierAttributeServiceInterface {
            /**
             * @param ArrayObject<int, string> $realms
             */
            public function __construct(private ArrayObject $realms, private ?RuntimeException $failure) {}

            public function ensureUserIdentifierAttribute(string $realm, EnsureUserIdentifierAttributeDto $dto): void
            {
                if ($this->failure !== null) {
                    throw $this->failure;
                }

                $this->realms[] = $realm;
            }
        };
    }
}
