<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/** Materialize related totals and rows before leaving the read-only snapshot. */
final class ReportSnapshot
{
    public static function read(BaseConnection $db, callable $read): ?array
    {
        if ($db->transDepth !== 0 || !$db->transStatus()
            || !$db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY')
            || !$db->transBegin()) {
            throw new \RuntimeException('Report snapshot unavailable.');
        }
        try {
            $result = $read();
            if (!$db->transStatus() || !$db->transCommit()) {
                throw new \RuntimeException('Report snapshot failed.');
            }
            return $result;
        } finally {
            if ($db->transDepth > 0) {
                $db->transRollback();
            }
        }
    }
}
