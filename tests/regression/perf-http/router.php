<?php
$started = hrtime(true);
$dir = getenv('DENTA_LIVE');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$clinical = getenv('PERF_WORKLOAD') === 'administrator' && getenv('CLINICAL_HTTP') === '1';
$workspace = getenv('PERF_WORKLOAD') === 'administrator' && getenv('WORKSPACE_PAGES');
$interactive = getenv('PERF_WORKLOAD') === 'mixed-v1' && getenv('PERF_INTERACTION') === '1';
if (PHP_SAPI !== 'cli-server' || !$dir || $_SERVER['REMOTE_ADDR'] !== '127.0.0.1'
    || $_SERVER['HTTP_HOST'] !== '127.0.0.1:57591'
    || !getenv('PERF_KEY') || !hash_equals(getenv('PERF_KEY'), $_SERVER['HTTP_X_PERF'] ?? '')
    || !($clinical ? match ($_SERVER['REQUEST_METHOD']) {
        'GET' => $path === '/auth/login' || preg_match('#^/(?:patient|file/download)/[1-9][0-9]*$#D', $path),
        'POST' => $path === '/auth/login' || preg_match('#^/patient/[1-9][0-9]*/attachments/upload$#D', $path),
        default => false,
    } : match ($_SERVER['REQUEST_METHOD']) {
        'GET' => in_array($path, ['/auth/login', '/providers', '/snapshot'], true)
            || ($interactive && in_array($path, ['/dashboard', '/patients', '/patient/get-statistics',
                '/api/search/patients', '/finance/statements', '/examination/create',
                '/language/switch/en', '/language/switch/ar'], true))
            || ($workspace && in_array($path, array_map(static fn ($page) => '/' . $page,
                explode(' ', getenv('WORKSPACE_PAGES') . ' language/switch/en language/switch/ar')), true))
            || preg_match('#^/patient/[1-9][0-9]*$#D', $path),
        'POST' => in_array($path, ['/auth/login', '/providers/data', '/fixture'], true)
            || ($interactive && $path === '/patient/get-data'),
        default => false,
    })) {
    http_response_code(403);
    exit;
}
define('FCPATH', dirname(__DIR__, 3) . '/public/');
require FCPATH . '../scripts/TestDatabasePreflight.php';
require __DIR__ . '/../provider-live/check.php';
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
class PerfBoot extends \CodeIgniter\Boot
{
    protected static function initializeCodeIgniter(): \CodeIgniter\CodeIgniter
    {
        verifyProviderCopy();
        global $dir, $path, $started, $clinical, $workspace, $interactive;
        if ((int)file_get_contents($dir.'/m.pid') !== (int)getenv('PERF_PID')
            || !is_dir('/proc/'.getenv('PERF_PID'))
            || realpath(config('Session')->savePath) !== $dir.'/runtime/session') {
            throw new RuntimeException('Runtime mismatch');
        }
        if (in_array($path, ['/fixture','/snapshot'], true)) {
            require __DIR__.'/fixture.php';
            exit;
        }
        if ($workspace && $path === '/dashboard') {
            \CodeIgniter\Events\Events::on('post_system', static function () use ($dir) {
                $staff = new \App\Services\WhatsAppStaffSession(new \App\Libraries\IonAuth(), session(),
                    new \App\Models\ClinicUserModel(), new \App\Services\PermissionService());
                $clinic = (int) session('active_clinic_id');
                $verified = $staff->confirm($clinic)();
                file_put_contents($dir.'/staff-check', json_encode([
                    ($verified['verified'] ?? false) && $verified['actor'] === (int) session('user_id'),
                    $staff->confirm($clinic + 1)() === null]));
            });
        }
        if ($clinical) {
            if (config('MediaDerivatives')->enabled) {
                throw new RuntimeException('Derivatives must remain disabled');
            }
            if (str_ends_with($path, '/attachments/upload') && isset($_SERVER['HTTP_X_UPLOAD_OUTCOME'])) {
                require __DIR__ . '/../administrator/upload-outcome.php';
            }
        }
        $count = $errors = $seconds = 0;
        \CodeIgniter\Events\Events::on('DBQuery', static function ($query) use (&$count, &$errors, &$seconds) {
            $count++;
            $errors += (int)$query->hasError();
            $seconds += (float)$query->getDuration(9);
        });
        $dispatch = hrtime(true);
        register_shutdown_function(static function () use ($dir, $started, $dispatch, $interactive, $path, &$count, &$errors, &$seconds) {
            $metrics = [
                'app_ms'=>(hrtime(true)-$dispatch)/1e6, 'guard_ms'=>($dispatch-$started)/1e6,
                'queries'=>$count, 'errors'=>$errors, 'db_ms'=>$seconds*1000,
                'peak_bytes'=>memory_get_peak_usage(true),
            ];
            if ($interactive && isset($_SERVER['HTTP_X_INTERACTION'])) {
                file_put_contents($dir.'/interactions', json_encode([$path, $metrics], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
                return;
            }
            file_put_contents($dir.'/sample.tmp', json_encode($metrics, JSON_THROW_ON_ERROR));
            rename($dir.'/sample.tmp', $dir.'/sample');
        });
        return parent::initializeCodeIgniter();
    }
}
exit(PerfBoot::bootWeb($paths));
