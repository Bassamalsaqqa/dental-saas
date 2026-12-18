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
if ($config->defaultGroup !== "tests" || $errors || (int) $config->tests['port'] !== 3307) { fwrite(STDERR, 'Unsafe test target'); exit(2); }
$db = \Config\Database::connect("tests");
$db->initialize();
$ownership = \Scripts\TestDatabasePreflight::verifyOwnershipForReset($db);
$liveErrors = \Scripts\TestDatabasePreflight::validateLiveConnection($db);
if ($liveErrors || !$ownership['allowed']) { fwrite(STDERR, 'Disposable database identity/ownership validation failed.'); exit(2); }
$db->query('SET SESSION innodb_lock_wait_timeout = 8');
[$script, $clinic, $actor, $item] = $argv;
session()->set(['active_clinic_id'=>(int) $clinic, 'user_id'=>(int) $actor]);
echo $db->connID->thread_id."\n";
$result = (new \App\Services\InventoryUsageService())->record((int) $clinic, [
    'usage_date'=>date('Y-m-d'), 'items'=>[['item_id'=>$item, 'quantity'=>2]],
], (int) $actor);
exit(!$result['success'] && str_contains($result['message'], 'Insufficient stock') && !$db->transDepth ? 0 : 3);
