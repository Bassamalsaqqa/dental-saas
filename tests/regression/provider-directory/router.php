<?php
// Opt in to the authenticated list POST only in this parity router.
if (getenv('PERF_KEY') && hash_equals(getenv('PERF_KEY'), $_SERVER['HTTP_X_PERF'] ?? '')
    && (($_SERVER['REQUEST_METHOD'] === 'POST' && $_SERVER['REQUEST_URI'] === '/finance/payouts/data')
    || ($_SERVER['REQUEST_METHOD'] === 'GET' && preg_match(
    '#^/(providers/stats|inventory/suppliers/[1-9][0-9]*|finance/payouts|finance/[1-9][0-9]*|users/[1-9][0-9]*)$#D',
    $_SERVER['REQUEST_URI']
)))) {
    define('DIRECTORY_PARITY', true);
    require __DIR__.'/../provider-live/router.php';
    exit;
}
require __DIR__.'/../perf-http/router.php';
