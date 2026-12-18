<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('PERF_WORKLOAD') !== 'administrator') {
    throw new RuntimeException('Run through administrator/run.py');
}
require_once 'scripts/TestDatabasePreflight.php';
require_once __DIR__ . '/../provider-live/check.php';
\Scripts\TestDatabasePreflight::enforceEnvironment();
$privateRuntime = getenv('DENTA_LIVE') . '/runtime/';
if (defined('WRITEPATH') && WRITEPATH !== $privateRuntime) {
    throw new RuntimeException('Unexpected test runtime');
}
defined('WRITEPATH') || define('WRITEPATH', $privateRuntime);
require 'system/Test/bootstrap.php';
verifyProviderCopy();
