<?php

declare(strict_types=1);

namespace SWBackupIt\Core\Support;

/**
 * Availability of PHP functions that hosts commonly remove via `disable_functions`.
 *
 * Since PHP 8 calling a disabled function throws `Error: Call to undefined function`, which `@` does not suppress.
 * Optional functionality therefore checks here before calling.
 */
final class PhpFunctions
{
    public static function available(string $name): bool
    {
        return function_exists($name) && !in_array(strtolower($name), self::disabled(), true);
    }

    /**
     * @param list<string> $names
     * @return list<string> The names that cannot be called.
     */
    public static function unavailable(array $names): array
    {
        return array_values(array_filter($names, static fn (string $name): bool => !self::available($name)));
    }

    /**
     * @return list<string> Lower-cased entries of `disable_functions`.
     */
    public static function disabled(?string $setting = null): array
    {
        if ($setting === null) {
            $setting = function_exists('ini_get') ? (string) ini_get('disable_functions') : '';
        }

        return array_values(array_filter(array_map(
            static fn (string $name): string => strtolower(trim($name)),
            explode(',', $setting),
        ), static fn (string $name): bool => $name !== ''));
    }
}
