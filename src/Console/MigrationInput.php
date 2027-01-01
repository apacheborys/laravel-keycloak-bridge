<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Console;

use Apacheborys\LaravelKeycloakBridge\UserEntityConfigs;
use InvalidArgumentException;

/**
 * The options the migration commands share.
 *
 * @internal
 */
final class MigrationInput
{
    /**
     * @param mixed $asked the repeatable --class option
     *
     * @return list<class-string> the asked models, or every configured one
     *
     * @throws InvalidArgumentException naming a model that is not configured
     */
    public static function classes(mixed $asked, UserEntityConfigs $configs): array
    {
        $configured = [];
        foreach ($configs->all as $config) {
            $className = $config->getClassName();
            if (class_exists($className)) {
                $configured[] = $className;
            }
        }

        if ($configured === []) {
            throw new InvalidArgumentException('keycloak.user_entities configures no model.');
        }

        $requested = array_map(static fn(string $model): string => ltrim($model, '\\'), OptionValues::strings($asked));
        if ($requested === []) {
            return $configured;
        }

        $classes = [];
        foreach (array_unique($requested) as $model) {
            $className = array_find($configured, static fn(string $known): bool => $known === $model);
            if ($className === null) {
                throw new InvalidArgumentException(sprintf(
                    'Not configured in keycloak.user_entities: %s. Configured: %s.',
                    $model,
                    implode(', ', $configured),
                ));
            }

            $classes[] = $className;
        }

        return $classes;
    }

    /**
     * @throws InvalidArgumentException when the value is given and is not a positive whole number
     */
    public static function integer(mixed $value, string $option): ?int
    {
        return $value === null ? null : self::required($value, $option);
    }

    /**
     * @throws InvalidArgumentException when the value is not a positive whole number
     */
    public static function required(mixed $value, string $option): int
    {
        if (!is_string($value) || preg_match('/^[1-9]\d*\z/', $value) !== 1) {
            throw new InvalidArgumentException(sprintf('%s must be a positive whole number.', $option));
        }

        return (int) $value;
    }
}
