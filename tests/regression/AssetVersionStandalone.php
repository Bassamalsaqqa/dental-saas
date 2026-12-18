<?php
declare(strict_types=1);

$views = __DIR__ . '/../../app/Views/';
if (($argv[1] ?? '') === '--probe') {
    define('FCPATH', $argv[2]);
    $version = require $views . 'errors/html/asset_version.php';
    echo 'assets/example.css?v=' . $version('assets/example.css');
    exit;
}

$n = 0;
function check(bool $ok, string $message): void
{
    global $n;
    if (!$ok) { throw new RuntimeException($message); }
    $n++;
}

function setFixtureMtime(string $file, int $timestamp): void
{
    check(touch($file, $timestamp), 'Could not set fixture timestamp');
    clearstatcache(true, $file);
    check(filemtime($file) === $timestamp, 'Fixture timestamp differs from requested value');
}

function freshUrl(): string
{
    $process = proc_open([PHP_BINARY, __FILE__, '--probe', FCPATH], [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('Cannot launch PHP probe'); }
    $url = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    check(proc_close($process) === 0, 'Independent process failed');
    return $url;
}

$errorVersion = require $views . 'errors/html/asset_version.php';
check($errorVersion('assets/example.css') === 'missing', 'Pre-bootstrap fallback');
$root = sys_get_temp_dir() . '/denta-assets-' . bin2hex(random_bytes(8)) . '/public';
if (!mkdir($root . '/assets', 0700, true)) { throw new RuntimeException('Fixture directory unavailable'); }
define('FCPATH', $root . DIRECTORY_SEPARATOR);
require __DIR__ . '/../../app/Helpers/asset_helper.php';
$file = $root . '/assets/example.css';
$link = $root . '/assets/link.css';
$outside = $root . '-outside.css';
try {
    file_put_contents($file, 'body{}');
    setFixtureMtime($file, 1700000000);
    $first = freshUrl();
    check($first === 'assets/example.css?v=' . hash('sha256', 'body{}'), 'Exact content URL');
    check(asset_version('assets/example.css') === hash('sha256', 'body{}'), 'First request read');
    file_put_contents($file, 'html{}');
    setFixtureMtime($file, 1700000000);
    check(asset_version('assets/example.css') === hash('sha256', 'body{}'), 'Request memoization');
    $changed = freshUrl();
    check($changed === 'assets/example.css?v=' . hash('sha256', 'html{}'), 'Same size and mtime replacement');
    setFixtureMtime($file, 1700001000);
    check(freshUrl() === $changed, 'Timestamp-only change');
    file_put_contents($file, 'body{}');
    setFixtureMtime($file, 1700000000);
    check(freshUrl() === $first, 'Rollback restores URL');
    check(asset_version('assets/absent.css') === 'missing', 'Missing asset');
    check(asset_version('assets') === 'missing', 'Directory rejected');
    check(symlink($file, $link), 'Internal symlink fixture');
    check(asset_version('assets/link.css') === hash('sha256', 'body{}'), 'Contained target');
    check(copy($file, $outside) && symlink($outside, $root . '/escape.css'), 'Sibling prefix fixture');
    check(asset_version('escape.css') === 'missing', 'Outside symlink denied');
    foreach (['', '../example.css', 'assets/../assets/example.css', '/assets/example.css', "assets\\example.css",
              'assets/example.css?x=1', 'assets/example.css#x', "assets/invalid\0.css", 'https://example.org/a'] as $bad) {
        check(asset_version($bad) === 'missing', 'Invalid path denied');
    }
    $styles = ['css/tailwind.css', 'vendor/fontawesome/css/all.min.css'];
    $legacy = [...$styles, 'js/search-recovery.js', 'js/select2-init.js'];
    foreach ([
        'layouts/print' => $styles,
        'layouts/main_control_plane' => $legacy,
        'layouts/main_auth' => [...$legacy, 'css/app-drawer.css', 'css/studio-security.css', 'js/app-modal.js',
            'js/navigation-context.js', 'js/app-drawer.js', 'js/contextual-workspace.js'],
        'kiosk/check_in' => ['js/studio-kiosk-access.js'],
        'layouts/studio' => ['js/studio-grid.js'],
        'layouts/studio_control_plane' => ['js/studio-grid.js'],
        'errors/html/studio_status' => ['css/studio-theme.css', 'css/studio-status.css'],
        'errors/html/error_exception' => ['css/tailwind.css'],
    ] as $view => $assets) {
        $source = file_get_contents($views . $view . '.php');
        check(!str_contains($source, '?v=<?= time()'), $view . ' has no timestamp versions');
        $helper = str_starts_with($view, 'errors/') ? '$errorAssetVersion' : 'asset_version';
        foreach ($assets as $asset) {
            check(str_contains($source, "base_url('assets/$asset') ?>?v=<?= esc({$helper}('assets/$asset')"),
                "$view versions $asset");
            check(is_readable(__DIR__ . '/../../public/assets/' . $asset), "$asset available");
        }
    }
    $panel = file_get_contents($views . 'components/money_trail_panel.php');
    check(str_contains($panel, "json_encode(base_url('assets/js/studio-grid.js').'?v='.asset_version('assets/js/studio-grid.js'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)"), 'Encoded dynamic grid URL');
    check(str_contains($panel, 'script[src*="/studio-grid.js"]'), 'Duplicate guard accepts query strings');
    echo json_encode(['status'=>'PASS','checks'=>$n]), PHP_EOL;
} finally {
    foreach ([$link, $root . '/escape.css', $outside, $file] as $path) {
        if (is_link($path) || is_file($path)) { unlink($path); }
    }
    rmdir($root . '/assets');
    rmdir($root);
    rmdir(dirname($root));
}
