<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Eloquent;

use Apacheborys\KeycloakBridgeCore\Config\PropertyReaderInterface;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Override;

/**
 * Reads mapped properties of Eloquent models through getAttribute(), so casts and accessors apply (TDD-005 §4.4).
 * Eloquent attributes are not declared properties, so any name is accepted when the configuration is built; a name
 * that is neither an attribute, an accessor nor a relation fails at the first read. `keycloak:check` reads every
 * mapped property of one row to find that early.
 */
final readonly class EloquentAttributeReader implements PropertyReaderInterface
{
    #[Override]
    public function assertReadable(string $className, string $property): void
    {
        if (!is_subclass_of($className, Model::class)) {
            throw new InvalidArgumentException(
                sprintf('"%s" is not an Eloquent model: it cannot be read by attribute.', $className),
            );
        }
    }

    #[Override]
    public function read(object $localUser, string $property): mixed
    {
        if (!$localUser instanceof Model) {
            throw new InvalidArgumentException(
                sprintf('"%s" is not an Eloquent model: it cannot be read by attribute.', $localUser::class),
            );
        }

        if (
            !array_key_exists($property, $localUser->getAttributes())
            && !$localUser->hasGetMutator($property)
            && !$localUser->hasAttributeMutator($property)
            && !$localUser->isRelation($property)
        ) {
            throw new InvalidArgumentException(
                sprintf('Configured attribute property "%s" was not found on "%s".', $property, $localUser::class),
            );
        }

        return $localUser->getAttribute($property);
    }
}
