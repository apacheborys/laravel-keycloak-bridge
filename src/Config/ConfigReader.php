<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Config;

use InvalidArgumentException;

/**
 * Reads typed values from a nested configuration array by dotted key, with errors that name the full key.
 *
 * @internal
 */
final readonly class ConfigReader
{
    /**
     * @param array<mixed> $config
     */
    public function __construct(private array $config, private string $prefix) {}

    public function string(string $key, ?string $default = null): string
    {
        $value = $this->value($key) ?? $default;
        if (!is_string($value) || trim($value) === '') {
            throw $this->error($key, 'must be a non-blank string');
        }

        return $value;
    }

    public function optionalString(string $key): ?string
    {
        $value = $this->value($key);
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_string($value) || trim($value) === '') {
            throw $this->error($key, 'must be a non-blank string or null');
        }

        return $value;
    }

    public function int(string $key, int $default): int
    {
        $value = $this->value($key) ?? $default;
        if (is_string($value) && preg_match('/^-?\d+$/D', $value) === 1) {
            $value = (int) $value;
        }

        if (!is_int($value)) {
            throw $this->error($key, 'must be a whole number');
        }

        return $value;
    }

    public function float(string $key, float $default): float
    {
        $value = $this->value($key) ?? $default;
        if (is_string($value) && is_numeric($value)) {
            $value = (float) $value;
        }

        if (!is_int($value) && !is_float($value)) {
            throw $this->error($key, 'must be a number');
        }

        return (float) $value;
    }

    public function bool(string $key, bool $default): bool
    {
        $value = $this->value($key) ?? $default;
        if (!is_bool($value)) {
            throw $this->error($key, 'must be true or false');
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    public function stringList(string $key, bool $allowEmpty = false): array
    {
        $value = $this->value($key) ?? [];
        if (!is_array($value) || !array_is_list($value)) {
            throw $this->error($key, 'must be a list of non-blank strings');
        }

        $strings = [];
        foreach ($value as $item) {
            if (!is_string($item) || trim($item) === '') {
                throw $this->error($key, 'must be a list of non-blank strings');
            }

            $strings[] = $item;
        }

        if ($strings === [] && !$allowEmpty) {
            throw $this->error($key, 'must list at least one value');
        }

        return $strings;
    }

    /**
     * @return array<class-string, array<mixed>>
     */
    public function userEntities(string $key): array
    {
        $value = $this->value($key) ?? [];
        if (!is_array($value)) {
            throw $this->error($key, 'must map model classes to their configuration');
        }

        $entities = [];
        foreach ($value as $className => $entity) {
            if (!is_string($className) || !class_exists($className)) {
                throw $this->error($key, sprintf('names a class that does not exist: "%s"', (string) $className));
            }

            if (!is_array($entity)) {
                throw $this->error($key . '.' . $className, 'must be an array');
            }

            $entities[$className] = $entity;
        }

        return $entities;
    }

    private function value(string $key): mixed
    {
        $value = $this->config;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return null;
            }

            $value = $value[$segment];
        }

        return $value;
    }

    private function error(string $key, string $problem): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf('%s.%s %s.', $this->prefix, $key, $problem));
    }
}
