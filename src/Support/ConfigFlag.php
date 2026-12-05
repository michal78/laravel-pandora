<?php

declare(strict_types=1);

namespace Pandora\Support;

use Illuminate\Contracts\Config\Repository as Config;

/**
 * Read an on/off switch from configuration the way an operator wrote it.
 *
 * Laravel's `env()` turns `true`/`false` into booleans and leaves `1`, `0`,
 * `on`, `yes` and friends as strings. Comparing the result with `!== true`
 * therefore read `PANDORA_AUTOMATION_ENABLED=1` as OFF -- a switch that
 * silently does the opposite of what it says.
 *
 * PHP's boolean filter semantics instead: `1`, `true`, `on`, `yes` are on;
 * `0`, `false`, `off`, `no` and the empty string are off. Anything else --
 * a typo, an array -- falls back to the default rather than guessing.
 *
 * @internal
 */
final class ConfigFlag
{
    public static function enabled(Config $config, string $key, bool $default): bool
    {
        return self::cast($config->get($key, $default), $default);
    }

    public static function cast(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === null) {
            return $default;
        }

        if (! is_scalar($value)) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
    }
}
