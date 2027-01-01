<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge;

use Apacheborys\KeycloakBridgeCore\Config\BridgeConfig;
use Apacheborys\KeycloakBridgeCore\Config\ConfigReader;
use Apacheborys\LaravelKeycloakBridge\Migration\MigrationSettings;
use InvalidArgumentException;

/**
 * config/keycloak.php: the keys every bridge has, checked by the core's BridgeConfig, and the two keys of this
 * bridge, read with the same reader so that the errors look alike (keycloak-cluster TASK-081).
 */
final readonly class Settings
{
    /** The config key the bridge's configuration is under. */
    public const string CONFIG = 'keycloak';

    /** The guard's user is built from the token, with no read of a user store. */
    public const string USER_TOKEN = 'token';

    /** The guard's user is the guard provider's user of the token's local id. */
    public const string USER_PROVIDER = 'provider';

    /**
     * @param ?string $cacheStore the Laravel cache store the bridge caches in; the default store when null
     */
    public function __construct(
        public BridgeConfig $config,
        public string $userMode,
        public ?string $cacheStore,
        public MigrationSettings $migration = new MigrationSettings(),
    ) {}

    /**
     * @param array<mixed> $config the app's config('keycloak')
     *
     * @throws InvalidArgumentException naming the first wrong key
     */
    public static function fromArray(array $config): self
    {
        $reader = new ConfigReader($config, self::CONFIG);

        return new self(
            BridgeConfig::fromArray($config, self::CONFIG),
            $reader->oneOf('security.user', [self::USER_TOKEN, self::USER_PROVIDER], self::USER_TOKEN),
            $reader->optionalString('cache_store'),
            MigrationSettings::fromArray($config, self::CONFIG),
        );
    }
}
