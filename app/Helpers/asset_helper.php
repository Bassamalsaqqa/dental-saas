<?php

/** Stable request-local content versioning for public assets, never private storage. */
function asset_version(string $relative): string
{
    static $versions = [];
    if (isset($versions[$relative])) { return $versions[$relative]; }
    if ($relative === '' || preg_match('~[^a-zA-Z0-9_./-]~', $relative)
        || str_starts_with($relative, '/') || in_array('..', explode('/', $relative), true)) {
        return 'missing';
    }
    $root = realpath(FCPATH);
    $path = $root === false ? false : realpath($root . DIRECTORY_SEPARATOR . $relative);
    if ($path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR)
        || !is_file($path) || !is_readable($path)) {
        return $versions[$relative] = 'missing';
    }
    // A file can disappear between the readability check and opening the stream.
    $digest = @hash_file('sha256', $path);
    return $versions[$relative] = $digest === false ? 'missing' : $digest;
}
