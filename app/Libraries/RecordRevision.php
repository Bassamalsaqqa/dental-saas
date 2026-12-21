<?php

namespace App\Libraries;

/**
 * Compare reviewed server data with a new read under the writer's lock.
 * The caller chooses the authoritative fields, including owner and record IDs,
 * and orders sets such as grants by stable ID. Never include credentials.
 */
final class RecordRevision
{
    public static function of(string $kind, array ...$parts): string
    {
        foreach ($parts as &$part) {
            ksort($part, SORT_STRING);
        }
        return hash('sha256', serialize([$kind, ...$parts]));
    }

    public static function matches(mixed $submitted, string $current): bool
    {
        return is_string($submitted) && strlen($current) === 64 && hash_equals($current, $submitted);
    }

    public static function check(mixed $submitted, string $current): void
    {
        if (!self::matches($submitted, $current)) {
            throw new RecordChanged();
        }
    }
}
