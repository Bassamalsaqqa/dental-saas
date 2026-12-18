<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('PERF_WORKLOAD') !== 'administrator') {
    throw new RuntimeException('Run through administrator/run.py');
}
require_once 'scripts/TestDatabasePreflight.php';
require_once __DIR__ . '/../provider-live/check.php';
\Scripts\TestDatabasePreflight::enforceEnvironment();
define('WRITEPATH', getenv('DENTA_LIVE') . '/runtime/');
require 'system/Test/bootstrap.php';
verifyProviderCopy();
