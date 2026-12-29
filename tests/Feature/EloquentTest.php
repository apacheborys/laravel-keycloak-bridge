<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Feature;

use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;
use Apacheborys\LaravelKeycloakBridge\Eloquent\EloquentAttributeReader;
use Apacheborys\LaravelKeycloakBridge\Eloquent\EloquentLocalUserIterator;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\LegacyHashUser;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\Profile;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\User;
use Apacheborys\LaravelKeycloakBridge\Tests\TestCase;
use Apacheborys\LaravelKeycloakBridge\UserEntityConfigs;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

/**
 * Eloquent attributes are read with getAttribute(), so casts, accessors and relations apply; a name the model does
 * not know fails instead of reading null (TDD-005 §4.5.3).
 */
final class EloquentTest extends TestCase
{
    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function readable(): iterable
    {
        yield 'a column' => ['email', 'ada@example.test'];
        yield 'a cast column' => ['tier', 3];
        yield 'a null column' => ['keycloak_id', null];
        yield 'an Attribute accessor' => ['display_name', 'ADA LOVELACE'];
        yield 'a get mutator' => ['legacy_code', 'legacy-ada@example.test'];
    }

    #[DataProvider('readable')]
    public function testReadsAnAttribute(string $property, mixed $expected): void
    {
        $user = self::user(['tier' => '3'])->fresh();
        self::assertInstanceOf(User::class, $user);

        self::assertSame($expected, new EloquentAttributeReader()->read($user, $property));
    }

    public function testReadsARelation(): void
    {
        $user = self::user();
        Profile::query()->create(['user_id' => $user->id, 'name' => 'p']);

        self::assertInstanceOf(Profile::class, new EloquentAttributeReader()->read($user, 'profile'));
    }

    public function testAnUnknownNameFails(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Configured attribute property "nickname" was not found on "' . User::class . '".',
        );

        new EloquentAttributeReader()->read(self::user(), 'nickname');
    }

    public function testOnlyReadsEloquentModels(): void
    {
        $reader = new EloquentAttributeReader();

        try {
            $reader->read(new stdClass(), 'id');
            self::fail('A plain object is not read.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('is not an Eloquent model', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $reader->assertReadable(stdClass::class, 'id');
    }

    public function testAModelPassesTheBootCheckWithAnyName(): void
    {
        $config = UserEntityConfig::fromArray(
            User::class,
            ['realm' => 'users', 'attributes_map' => [['property' => 'id'], ['property' => 'anything']]],
            new EloquentAttributeReader(),
        );

        self::assertSame(User::class, $config->getClassName());
    }

    public function testTheLocalUserIteratorListsTheKeycloakIdsOfTheRealm(): void
    {
        self::user(['email' => 'a@example.test', 'keycloak_id' => 'kc-a']);
        self::user(['email' => 'b@example.test', 'keycloak_id' => '']);
        self::user(['email' => 'c@example.test']);
        $configs = new UserEntityConfigs([
            UserEntityConfig::fromArray(User::class, ['realm' => 'users'], new EloquentAttributeReader()),
            UserEntityConfig::fromArray(LegacyHashUser::class, ['realm' => 'other'], new EloquentAttributeReader()),
        ]);
        $iterator = new EloquentLocalUserIterator($configs);

        self::assertSame(['kc-a'], iterator_to_array($iterator->keycloakUserIds('users'), false));
        self::assertSame(['kc-a'], iterator_to_array($iterator->keycloakUserIds('other'), false));
        self::assertSame([], iterator_to_array($iterator->keycloakUserIds('third'), false));
    }

    public function testTheTraitGivesTheKeycloakGetters(): void
    {
        $user = self::user(['keycloak_id' => '6b0f1c34-1f7d-4b8e-9d4d-7d9b7a6a5c21', 'email_verified_at' => now()]);

        self::assertSame($user->id, $user->getId());
        self::assertSame('6b0f1c34-1f7d-4b8e-9d4d-7d9b7a6a5c21', $user->getKeycloakId());
        self::assertSame('ada@example.test', $user->getUsername());
        self::assertSame('ada@example.test', $user->getEmail());
        self::assertTrue($user->isEmailVerified());
        self::assertSame('Ada', $user->getFirstName());
        self::assertSame('Lovelace', $user->getLastName());
        self::assertSame([], $user->getRoles());
        self::assertSame($user->created_at?->getTimestamp(), $user->getCreatedAt()->getTimestamp());
        self::assertTrue($user->isEnabled());
    }

    public function testTheTraitDefaultsForAnEmptyUser(): void
    {
        $user = new User(['name' => 'Plato', 'email' => 'plato@example.test']);

        self::assertNull($user->getKeycloakId());
        self::assertFalse($user->isEmailVerified());
        self::assertSame('Plato', $user->getFirstName());
        self::assertSame('', $user->getLastName());
        $user->setAttribute('first_name', 'Aristocles');
        $user->setAttribute('last_name', 'of Athens');
        self::assertSame('Aristocles', $user->getFirstName());
        self::assertSame('of Athens', $user->getLastName());
        $user->setAttribute('keycloak_id', '');
        self::assertNull($user->getKeycloakId());
        self::assertInstanceOf(DateTimeImmutable::class, $user->getCreatedAt());
        self::assertSame('', new User()->getEmail());
    }
}
