<?php
function verifyProviderCopy(): void
{
    $c = config('Database');
    $dir = getenv('DENTA_LIVE');
    if (!$dir || realpath(WRITEPATH) !== $dir . '/runtime' || $c->defaultGroup !== 'tests'
        || $c->tests['hostname'] !== '127.0.0.1' || (int)$c->tests['port'] !== 3307 || $c->tests['DBPrefix'] !== ''
        || \Scripts\TestDatabasePreflight::validateConfigBeforeConnection($c->tests, $c->default)) {
        throw new RuntimeException('Private tests configuration required');
    }
    $db = \Config\Database::connect('tests');
    $live = $db->query('SELECT @@datadir path, @@port port, DATABASE() db, @@event_scheduler events')->getRowArray();
    if (rtrim($live['path'], '/') !== $dir . '/data' || (int)$live['port'] !== 3307 || $live['events'] !== 'OFF'
        || $live['db'] !== 'democa_dental_saas_test' || \Scripts\TestDatabasePreflight::validateLiveConnection($db)
        || $db->table('_test_db_marker')->countAllResults() !== 1
        || !\Scripts\TestDatabasePreflight::verifyOwnershipForReset($db)['allowed']
        || config('FinanceCheckout')->enabled) {
        throw new RuntimeException('Private disposable target required');
    }
}
