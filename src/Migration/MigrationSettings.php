<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Migration;

use Apacheborys\KeycloakBridgeCore\Assembly\BridgeServices;
use Apacheborys\KeycloakBridgeCore\Config\ConfigReader;
use InvalidArgumentException;

/**
 * keycloak.migration (keycloak-cluster TDD-010): moving the app's users into Keycloak and forwarding the passwords
 * the app changes.
 */
final readonly class MigrationSettings
{
    public const string DEFAULT_TABLE = 'keycloak_password_forwards';

    /**
     * @param int $lockTtl seconds a migration run holds its lock at most
     * @param ?string $connection the database connection of the forward table; the default one when null
     * @param ?string $secret seals each waiting password; the app's key when null
     */
    public function __construct(
        public int $lockTtl = BridgeServices::MIGRATION_LOCK_TTL,
        public ?string $connection = null,
        public string $table = self::DEFAULT_TABLE,
        #[\SensitiveParameter]
        public ?string $secret = null,
    ) {
        if ($lockTtl < 60) {
            throw new InvalidArgumentException('keycloak.migration.lock_ttl must be at least 60 seconds.');
        }
    }

    /**
     * @param array<mixed> $config the app's config('keycloak')
     */
    public static function fromArray(array $config, string $prefix): self
    {
        $reader = new ConfigReader($config, $prefix);

        return new self(
            $reader->int('migration.lock_ttl', BridgeServices::MIGRATION_LOCK_TTL),
            $reader->optionalString('migration.forward.connection'),
            $reader->string('migration.forward.table', self::DEFAULT_TABLE),
            $reader->optionalString('migration.forward.secret'),
        );
    }
}
