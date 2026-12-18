<?php
function verifyProviderCopy(): void
{
    $c = config('Database');
    $dir = getenv('DENTA_LIVE');
    $pid = getenv('PROVIDER_DB_PID');
    if (!$dir || !$pid || !ctype_digit($pid) || !is_dir('/proc/'.$pid)
        || trim(file_get_contents($dir.'/m.pid')) !== $pid
        || realpath(WRITEPATH) !== $dir . '/runtime' || $c->defaultGroup !== 'tests'
        || $c->tests['hostname'] !== '127.0.0.1' || (int)$c->tests['port'] !== 3307 || $c->tests['DBPrefix'] !== ''
        || \Scripts\TestDatabasePreflight::validateConfigBeforeConnection($c->tests, $c->default)) {
        throw new RuntimeException('Private tests configuration required');
    }
    $db = \Config\Database::connect('tests');
    $live = $db->query('SELECT @@pid_file pid_file, @@datadir path, @@port port, DATABASE() db, @@event_scheduler events')->getRowArray();
    if ($live['pid_file'] !== $dir.'/m.pid' || rtrim($live['path'], '/') !== $dir . '/data' || (int)$live['port'] !== 3307 || $live['events'] !== 'OFF'
        || $live['db'] !== 'democa_dental_saas_test' || \Scripts\TestDatabasePreflight::validateLiveConnection($db)
        || $db->table('_test_db_marker')->countAllResults() !== 1
        || !\Scripts\TestDatabasePreflight::verifyOwnershipForReset($db)['allowed']
        || config('FinanceCheckout')->enabled) {
        throw new RuntimeException('Private disposable target required');
    }
}
