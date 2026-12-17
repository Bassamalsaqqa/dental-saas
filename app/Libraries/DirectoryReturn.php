<?php

namespace App\Libraries;

final class DirectoryReturn
{
    /** Permit encoded search text only on known list routes. Never decode a path. */
    public static function normalize(string $target, array $allowed): ?string
    {
        [$path, $query] = array_pad(explode('?', $target, 2), 2, '');
        $keys = match ($path) {
            'users' => ['search', 'role', 'status', 'page'],
            'appointments' => ['search', 'view', 'date', 'status', 'page'],
            'prescriptions' => ['search', 'size', 'page'],
            'inventory' => ['search', 'size', 'page', 'sort'],
            default => [],
        };
        if (!$keys || !in_array($path, $allowed, true)) {
            return null;
        }
        if ($query === '') {
            return $path;
        }
        $params = [];
        foreach (explode('&', $query) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if (!in_array($key, $keys, true) || isset($params[$key]) || preg_match('/%(?![a-f0-9]{2})/i', $value)) {
                return null;
            }
            $value = urldecode($value);
            if (!preg_match('/^[\p{L}\p{M}\p{N} ._@%+\-]*$/uD', $value)
                || preg_match('/%[a-f0-9]{2}/i', $value)) {
                return null;
            }
            $params[$key] = $value;
        }
        return $path . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }
}
