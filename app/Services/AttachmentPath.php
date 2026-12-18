<?php

namespace App\Services;

/** Match the private layouts written by StorageService and the derivative builder. */
final class AttachmentPath
{
    /** Only authorized delivery may follow the configured uploads root alias. */
    public static function originalForDelivery(string $root, int $clinic, array $row): string
    {
        clearstatcache(true);
        $base = realpath($root);
        if ($base === false) {
            throw new \DomainException('Private storage unavailable.');
        }
        return self::original($base, $clinic, $row);
    }

    public static function original(string $root, int $clinic, array $row): string
    {
        $name = (string) ($row['file_name'] ?? '');
        if ($name === '' || strpbrk($name, "/\\\0") !== false
            || str_replace('\\', '/', $row['file_path']) !== "clinic_{$clinic}/{$name}") {
            throw new \DomainException('Invalid attachment location.');
        }
        return self::resolve($root, $clinic, $name);
    }

    public static function variant(string $root, int $clinic, array $row): string
    {
        $extension = match ($row['mime_type']) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw new \DomainException('Invalid derivative MIME.'),
        };
        $id = (int) $row['attachment_id'];
        $kind = $row['kind'];
        $hash = $row['source_sha256'];
        $name = "{$id}_{$kind}_{$hash}.{$extension}";
        if ($id < 1 || !in_array($kind, ['thumbnail', 'preview'], true)
            || !preg_match('/^[a-f0-9]{64}$/D', $hash)
            || $row['relative_path'] !== "clinic_{$clinic}/variants/{$name}") {
            throw new \DomainException('Invalid derivative location.');
        }
        return self::resolve($root, $clinic, $name, true);
    }

    private static function resolve(string $root, int $clinic, string $name, bool $variant = false): string
    {
        clearstatcache(true);
        $base = realpath($root);
        if ($clinic < 1 || !$base || is_link($root)) {
            throw new \DomainException('Private storage unavailable.');
        }
        $parts = ["clinic_{$clinic}"];
        if ($variant) {
            $parts[] = 'variants';
        }
        $parts[] = $name;
        $path = $base;
        foreach ($parts as $part) {
            $path .= DIRECTORY_SEPARATOR . $part;
            $actual = realpath($path);
            if (!$actual || is_link($path)
                || (PHP_OS_FAMILY === 'Windows' ? strcasecmp($actual, $path) !== 0 : $actual !== $path)) {
                throw new \DomainException('Private artifact unavailable.');
            }
        }
        if (!is_file($path)) {
            throw new \DomainException('Private file unavailable.');
        }
        return $path;
    }
}
