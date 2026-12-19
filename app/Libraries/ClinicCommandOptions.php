<?php

namespace App\Libraries;

/** CI passes --name=value as a key. Never treat a malformed scope as an omitted one. */
final class ClinicCommandOptions
{
    public static function parse(array $params, array $definitions, array $flags = []): ?array
    {
        // CI collapses repeated keys before run() and keeps only the last value.
        $seen = [];
        foreach ($_SERVER['argv'] ?? [] as $arg) {
            if (str_starts_with($arg, '-')) {
                $name = explode('=', ltrim($arg, '-'), 2)[0];
                if (isset($seen[$name])) {
                    return null;
                }
                $seen[$name] = true;
            }
        }

        $options = [];
        foreach ($params as $key => $value) {
            $parts = explode('=', (string) $key, 2);
            $name = $parts[0];
            if ($name === 'no-header' && $value === null && count($parts) === 1) {
                continue;
            }
            if (!isset($definitions['--' . $name]) || isset($options[$name])) {
                return null;
            }
            if (isset($parts[1])) {
                if ($value !== null) {
                    return null;
                }
                $value = $parts[1];
            }
            if (in_array($name, $flags, true)) {
                if ($value !== null) {
                    return null;
                }
                $options[$name] = true;
                continue;
            }
            if (!is_string($value) || trim($value) === '') {
                return null;
            }
            if ($name === 'clinic-id' || $name === 'plan-id') {
                if (!ctype_digit($value) || (int) $value < 1 || (int) $value > 4294967295) {
                    return null;
                }
                $value = (int) $value;
            }
            $options[$name] = $value;
        }
        return $options;
    }
}
