<?php
// Opt in to the authenticated list POST only in this parity router.
if (getenv('PERF_KEY') && hash_equals(getenv('PERF_KEY'), $_SERVER['HTTP_X_PERF'] ?? '')
    && (($_SERVER['REQUEST_METHOD'] === 'POST' && $_SERVER['REQUEST_URI'] === '/finance/payouts/data')
    || ($_SERVER['REQUEST_METHOD'] === 'GET' && preg_match(
    '#^/(providers/stats|inventory/suppliers/[1-9][0-9]*|finance/payouts|finance/[1-9][0-9]*|users/[1-9][0-9]*)$#D',
    $_SERVER['REQUEST_URI']
)))) {
    define('DIRECTORY_PARITY', true);
    // Inspect controller view data, independent of the separately rendered payment history.
    if (preg_match('#^/finance/[1-9][0-9]*$#D', $_SERVER['REQUEST_URI'])) {
        register_shutdown_function(static function (): void {
            $dir = getenv('DENTA_LIVE');
            if (!$dir || !is_file($dir.'/inspect-batch') || http_response_code() !== 200) {
                return;
            }
            $batch = [];
            foreach (\Config\Services::renderer()->getData()['provider_payouts'] as $payout) {
                $batch[$payout['id']] = array_map('intval', array_column($payout['payments'], 'id'));
            }
            file_put_contents($dir.'/batch', json_encode($batch, JSON_THROW_ON_ERROR));
        });
    }
    require __DIR__.'/../provider-live/router.php';
    exit;
}
require __DIR__.'/../perf-http/router.php';
