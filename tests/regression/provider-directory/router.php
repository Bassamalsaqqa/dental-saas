<?php
// Only extend the authenticated probe to real application GET routes.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && preg_match(
    '#^/(providers/stats|inventory/suppliers/[1-9][0-9]*|finance/payouts|users/[1-9][0-9]*)$#D',
    $_SERVER['REQUEST_URI']
) && getenv('PERF_KEY') && hash_equals(getenv('PERF_KEY'), $_SERVER['HTTP_X_PERF'] ?? '')) {
    require __DIR__.'/../provider-live/router.php';
    exit;
}
require __DIR__.'/../perf-http/router.php';
