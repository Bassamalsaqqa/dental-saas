<?php
if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1'
    || $_SERVER['HTTP_HOST'] !== '127.0.0.1:57591' || !getenv('DENTA_LIVE')) {
    http_response_code(403);
    exit;
}
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($_SERVER['REQUEST_METHOD'] !== 'GET'
    && !(defined('DIRECTORY_PARITY') && DIRECTORY_PARITY && $_SERVER['REQUEST_METHOD'] === 'POST' && $path === '/finance/payouts/data')
    && !($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($path, ['/auth/login','/finance/store'], true))) {
    http_response_code(405);
    exit;
}
define('FCPATH', dirname(__DIR__, 3) . '/public/');
$asset = realpath(FCPATH . ltrim(rawurldecode($path), '/'));
if ($asset && str_starts_with($asset, FCPATH . 'assets/') && is_file($asset)
    && in_array(pathinfo($asset, PATHINFO_EXTENSION), ['css','js','png','jpg','jpeg','svg','woff','woff2','ico'], true)) {
    return false;
}
require FCPATH . '../scripts/TestDatabasePreflight.php';
require __DIR__ . '/check.php';
\Scripts\TestDatabasePreflight::enforceEnvironment();
define('WRITEPATH', getenv('DENTA_LIVE') . '/runtime/');
foreach (['CI_ENVIRONMENT'=>'production','database.defaultGroup'=>'tests','app.forceGlobalSecureRequests'=>'false',
    'cookie.secure'=>'false','session.cookieName'=>'ci_session_saas','CI_DEBUG'=>'false'] as $k=>$v) {
    putenv($k . '=' . $v);
    $_ENV[$k] = $_SERVER[$k] = $v;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
chdir(FCPATH);
require FCPATH . '../app/Config/Polyfills.php';
require FCPATH . '../app/Config/Paths.php';
$paths = new \Config\Paths();
require $paths->systemDirectory . '/Boot.php';
class ProviderBrowserBoot extends \CodeIgniter\Boot
{
    protected static function initializeCodeIgniter(): \CodeIgniter\CodeIgniter
    {
        verifyProviderCopy();
        return parent::initializeCodeIgniter();
    }
}
// Observe the fresh controller flash on this exact redirect. The Studio
// layout does not consistently render error flashes on the destination.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $path === '/finance/store') {
    header_register_callback(static function (): void {
        if (($_SESSION['__ci_vars']['error'] ?? null) === 'new'
            && ($_SESSION['error'] ?? null) === lang('Finance.settlementConflictHelp')) {
            header('X-Provider-Conflict: 1');
        }
    });
}
exit(ProviderBrowserBoot::bootWeb($paths));
