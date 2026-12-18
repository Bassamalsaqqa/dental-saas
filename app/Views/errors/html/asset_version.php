<?php

// Exception rendering can precede helper discovery and public root initialization.
return static function (string $relative): string {
    if (!defined('FCPATH')) {
        return 'missing';
    }
    try {
        if (!function_exists('asset_version')) {
            $helper = dirname(__DIR__, 3) . '/Helpers/asset_helper.php';
            if (!is_readable($helper)) {
                return 'missing';
            }
            require_once $helper;
        }
        return asset_version($relative);
    } catch (Throwable) {
        return 'missing';
    }
};
