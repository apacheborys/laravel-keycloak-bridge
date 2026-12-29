<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Console;

/**
 * @internal
 */
final class OptionValues
{
    /**
     * @return list<string> the non-blank strings of a repeatable (`=*`) option, trimmed
     */
    public static function strings(mixed $option): array
    {
        $values = [];
        foreach (is_array($option) ? $option : [] as $value) {
            if (is_string($value) && trim($value) !== '') {
                $values[] = trim($value);
            }
        }

        return $values;
    }
}
