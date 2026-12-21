<?php

namespace App\Libraries;

final class DirectoryReturn
{
    /** Permit encoded search text only on known list routes. Never decode a path. */
    public static function normalize(string $target, array $allowed): ?string
    {
        [$path, $query] = array_pad(explode('?', $target, 2), 2, '');
        $keys = match ($path) {
            'roles', 'controlplane/roles' => ['search', 'status', 'page', 'record'],
            'users' => ['search', 'role', 'status', 'page'],
            'appointment', 'appointments' => ['search', 'search_ref', 'view', 'date', 'status', 'page'],
            'appointment/calendar', 'appointments/calendar' => ['date', 'mode', 'search', 'search_ref', 'status', 'type'],
            'prescriptions' => ['search', 'size', 'page'],
            'inventory' => ['search', 'size', 'page', 'sort'],
            'inventory/expired' => ['scope', 'search', 'size', 'page'],
            'inventory/low-stock' => ['search', 'size', 'page'],
            'inventory/movements' => ['movement_type', 'inventory_id', 'date_from', 'date_to', 'q', 'limit', 'page'],
            default => [],
        };
        $stockList = in_array($path, ['inventory/expired', 'inventory/low-stock', 'inventory/movements'], true);
        $roleList = in_array($path, ['roles', 'controlplane/roles'], true);
        $section = $roleList ? $path : explode('/', $path, 2)[0];
        if (!$keys || !in_array($section, $allowed, true)) {
            return null;
        }
        if ($query === '') {
            return $path;
        }
        $params = [];
        $keys[] = 'lang';
        foreach (explode('&', $query) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if (!in_array($key, $keys, true) || isset($params[$key]) || preg_match('/%(?![a-f0-9]{2})/i', $value)) {
                return null;
            }
            $value = urldecode($value);
            if ($roleList && (
                ($key === 'status' && !in_array($value, ['', 'active', 'inactive'], true))
                || (in_array($key, ['record', 'page'], true) && !preg_match('/^[1-9][0-9]{0,9}$/D', $value))
            )) {
                return null;
            }
            if ($key === 'lang' && !in_array($value, ['en', 'ar'], true)) {
                return null;
            }
            if ($key === 'search_ref' && !preg_match('/^[a-f0-9]{32}$/D', $value)) {
                return null;
            }
            if ($key === 'scope' && !in_array($value, ['expired', 'review', 'history'], true)) {
                return null;
            }
            // Only search accepts apostrophes, Arabic commas and embedded single slashes.
            $pattern = match (true) {
                !in_array($key, ['search', 'q'], true) => '~^[\p{L}\p{M}\p{N} ._@%+\-]*$~uD',
                $stockList || $roleList => '~^(?!/)(?!.*//)[\p{L}\p{M}\p{N}\p{Sc} (),·._@%+\x27’،/\-]*$~uD',
                default => '~^(?!/)(?!.*//)[\p{L}\p{M}\p{N} ._@%+\x27’،/\-]*$~uD',
            };
            if (!preg_match($pattern, $value)
                || preg_match('/%[a-f0-9]{2}/i', $value)) {
                return null;
            }
            $params[$key] = $value;
        }
        unset($params['lang']);
        if (!$params) {
            return $path;
        }
        return $path . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }
}
