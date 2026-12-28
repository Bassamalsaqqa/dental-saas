<?php
declare(strict_types=1);

namespace Tests\Support\Database;

use CodeIgniter\Database\BaseConnection;
use RuntimeException;
use Scripts\TestDatabasePreflight;

/** Metadata hashes from the a9f99281 recovery proof. Never import a dump or customer rows. */
final class InstalledDecember27
{
    private const DDL = 'afd89f87b8614900fea1fbe4f07257c828568b297185155bf3eea2ed802f3ee5';
    private const HISTORY = '64ce5b40dd88c8a1a4a897c49980a0e2f65881f7a4c4840ac2a2dddbb86c6156';
    private array $tables;
    private array $history;

    public function __construct(string $dir)
    {
        if (PHP_SAPI !== 'cli' || $dir === '') throw new RuntimeException('Private schema directory required');
        $this->tables = self::read($dir.'/schema-only.json', self::DDL);
        $this->history = self::read($dir.'/migration-history.json', self::HISTORY);
    }

    private static function read(string $path, string $hash): array
    {
        $bytes = file_get_contents($path);
        if ($bytes === false || hash('sha256', $bytes) !== $hash) throw new RuntimeException('Unrecognized schema metadata');
        return json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
    }

    public function createAndVerify(BaseConnection $db): void
    {
        if (TestDatabasePreflight::validateLiveConnection($db)
            || $db->listTables() !== ['_test_db_marker']
            || !TestDatabasePreflight::verifyOwnershipForReset($db)['allowed']) {
            throw new RuntimeException('Expected a fresh, owned disposable target');
        }
        $db->disableForeignKeyChecks();
        try {
            foreach ($this->tables as $ddl) $db->query($ddl);
        } finally {
            $db->enableForeignKeyChecks();
        }
        foreach ($this->tables as $table => $expected) {
            $actual = $db->query("SHOW CREATE TABLE `$table`")->getRowArray()['Create Table'];
            $actual = preg_replace('/ AUTO_INCREMENT=[0-9]+/', '', $actual);
            if ($actual !== $expected && $table === 'prescriptions') {
                // MariaDB can emit this one pair in reverse order. Preserve the entire definitions.
                $actual = preg_replace('/^(  CONSTRAINT `fk_prescription_visit` .+),\n(  CONSTRAINT `fk_prescriptions_clinics` .+)$/m', '$2,'."\n".'$1', $actual);
            }
            if ($actual !== $expected) throw new RuntimeException("Definition mismatch for $table");
        }
        $db->table('migrations')->insertBatch($this->history);
        $rows = $db->table('migrations')->select('id,version,class,group,namespace,time,batch')->orderBy('id')->get()->getResultArray();
        if (array_map(fn($row) => array_map('strval', $row), $rows)
            !== array_map(fn($row) => array_map('strval', $row), $this->history)) {
            throw new RuntimeException('Migration journal mismatch');
        }
    }
}
