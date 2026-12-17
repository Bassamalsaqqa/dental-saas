<?php

declare(strict_types=1);

namespace Tests\Support;

/** Optional handoff to the local mobile runner. It owns and removes the private directory. */
final class MobileRender
{
    public static function save(string $surface, string $locale, string $html, array $expected): void
    {
        $dir = getenv('DENTA_MOBILE_RENDER');
        if (!$dir) return;
        if (realpath($dir) !== $dir || !is_dir($dir) || str_starts_with($dir . '/', ROOTPATH)
            || !preg_match('/^denta-mobile-[a-zA-Z0-9]{6}$/D', basename($dir))
            || (fileperms($dir) & 0777) !== 0700 || fileowner($dir) !== posix_geteuid()) {
            throw new \RuntimeException('Private mobile render directory required.');
        }
        $file = fopen("$dir/$surface-$locale.json", 'xb');
        $body = json_encode(compact('html', 'expected'), JSON_THROW_ON_ERROR);
        if (!$file || fwrite($file, $body) !== strlen($body) || !fclose($file)) {
            throw new \RuntimeException('Incomplete mobile render.');
        }
    }
}
