<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\LocalPasswordHashesInterface;
use Apacheborys\LaravelKeycloakBridge\UserEntityConfigs;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * Empties the local hash of the user with a Keycloak id (keycloak-cluster ADR 0020), in every configured model. An
 * empty hash matches no password in Laravel's hashers, so the user's next login goes through Keycloak.
 */
final readonly class EloquentLocalPasswordHashes implements LocalPasswordHashesInterface
{
    public function __construct(private UserEntityConfigs $userEntityConfigs) {}

    #[Override]
    public function forget(string $keycloakId): bool
    {
        $updated = 0;
        foreach ($this->userEntityConfigs->all as $config) {
            $className = $config->getClassName();
            if (!is_subclass_of($className, Model::class)) {
                continue;
            }

            $model = new $className();
            $updated += $model->newQuery()->toBase()
                ->where(EloquentMigrationUserSource::COLUMN, $keycloakId)
                ->update([EloquentMigrationUserSource::passwordColumn($model) => '']);
        }

        return $updated > 0;
    }
}
