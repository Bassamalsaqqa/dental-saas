<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Services\SettingsService;

/** Server-side list navigation. Retain only the filters the controller actually applied. */
final class PlatformPage
{
    public readonly int $number;
    public readonly int $last;
    public readonly int $offset;

    public function __construct(
        public readonly int $total,
        mixed $requested,
        public readonly int $size = 100,
    ) {
        $raw = is_scalar($requested) ? SettingsService::normalizeToLatinDigits((string) $requested) : '';
        $this->last = max(1, (int) ceil($total / $size));
        $this->number = min($this->last, max(1, ctype_digit($raw) ? (int) $raw : 1));
        $this->offset = ($this->number - 1) * $size;
    }

    public static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    public static function option(mixed $value, array $allowed): string
    {
        $value = strtolower(self::text($value));
        return in_array($value, $allowed, true) ? $value : '';
    }

    public static function path(string $route, array $filters): string
    {
        $params = array_filter($filters, static fn($value) => $value !== '' && $value !== null);
        return 'controlplane/' . $route . ($params ? '?' . http_build_query($params) : '');
    }
}
