<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Eloquent;

use Apacheborys\KeycloakBridgeCore\Events\LocalUserIteratorInterface;
use Apacheborys\LaravelKeycloakBridge\UserEntityConfigs;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * The Keycloak ids held in the `keycloak_id` column of the configured Eloquent models of a realm, so that
 * `keycloak:events:reconcile` reports the local users missing in Keycloak. Models without the column are skipped.
 */
final readonly class EloquentLocalUserIterator implements LocalUserIteratorInterface
{
    public const string COLUMN = 'keycloak_id';

    public function __construct(private UserEntityConfigs $userEntityConfigs) {}

    #[Override]
    public function keycloakUserIds(string $realm): iterable
    {
        foreach ($this->userEntityConfigs->all as $config) {
            $className = $config->getClassName();
            if ($config->getRealm() !== $realm || !is_subclass_of($className, Model::class)) {
                continue;
            }

            $model = new $className();
            if (!$model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), self::COLUMN)) {
                continue;
            }

            $query = $model->newQuery()->toBase();
            $query->whereNotNull(self::COLUMN);
            foreach ($query->lazyById(500, $model->getKeyName())->pluck(self::COLUMN) as $id) {
                if (is_string($id) && $id !== '') {
                    yield $id;
                }
            }
        }
    }
}
