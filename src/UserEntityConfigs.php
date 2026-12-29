<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge;

use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;

/**
 * The parsed keycloak.user_entities, one container entry for every service that needs them.
 */
final readonly class UserEntityConfigs
{
    /**
     * @param list<UserEntityConfig> $all
     */
    public function __construct(public array $all) {}
}
