<?php

declare(strict_types=1);

// Actual mutators, instrumented only at the SQL transport boundary; disposable DB only.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
require $root . '/scripts/TestDatabasePreflight.php';
\Scripts\TestDatabasePreflight::enforceEnvironment();
require $root . '/vendor/autoload.php';
if (getenv("WRITEPATH")) { define("WRITEPATH", rtrim(getenv("WRITEPATH"), "/") . "/"); }
require $root . "/system/Test/bootstrap.php";
$config = new \Config\Database();
$errors = \Scripts\TestDatabasePreflight::validateConfigBeforeConnection($config->tests, $config->default);
if ($errors || (int) $config->tests['port'] !== 3307) { fwrite(STDERR, 'Unsafe test target'); exit(2); }
$db = new \CodeIgniter\Database\MySQLi\Connection($config->tests);
$db->initialize();
$ownership = \Scripts\TestDatabasePreflight::verifyOwnershipForReset($db);
$liveErrors = \Scripts\TestDatabasePreflight::validateLiveConnection($db);
if ($liveErrors || !$ownership['allowed']) { fwrite(STDERR, 'Disposable database identity/ownership validation failed.'); exit(2); }
$db->query('SET SESSION innodb_lock_wait_timeout = 8');
file_put_contents($argv[3], (string) $db->connID->thread_id);
$clinic = (int) $argv[1];
$id = (int) $argv[2];
try {
    \App\Services\PatientWriteLock::run($db, $clinic, $id, static function () use ($db, $clinic, $id) {
        return $db->table('odontograms')->insert(['clinic_id'=>$clinic,'patient_id'=>$id,
            'tooth_number'=>1,'tooth_position'=>'upper_right','condition_type'=>'healthy']);
    });
    exit(3);
} catch (DomainException $e) {
    exit(!$db->transDepth && !$db->table('patients')->where(['clinic_id'=>$clinic,'id'=>$id])->countAllResults() ? 0 : 4);
}
