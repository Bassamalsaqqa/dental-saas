<?php

// Loaded only by the private loopback router after the copy preflight.
if (PHP_SAPI !== 'cli-server' || getenv('CLINICAL_HTTP') !== '1' || !function_exists('verifyProviderCopy')) {
    throw new RuntimeException('Clinical supervisor required');
}

// CI derives the builder and result names from the concrete connection class.
class_alias(\CodeIgniter\Database\MySQLi\Builder::class, 'UploadBuilder');
class_alias(\CodeIgniter\Database\MySQLi\Result::class, 'UploadResult');

final class UploadConnection extends \CodeIgniter\Database\MySQLi\Connection
{
    private array $insertIds = [];
    private int $auditInserts = 0;

    public function query(string $sql, $binds = null, bool $setEscapeFlags = true, string $queryClass = '')
    {
        $result = parent::query($sql, $binds, $setEscapeFlags, $queryClass);
        if ($result && $this->transDepth === 1 && preg_match('/^INSERT INTO `?file_attachments`?/i', $sql)) {
            $this->insertIds[] = (int) $this->insertID();
            file_put_contents(WRITEPATH . 'upload-ids', $this->insertID() . PHP_EOL, FILE_APPEND | LOCK_EX);
        }
        if ($result && $this->transDepth === 1 && preg_match('/^INSERT INTO `?activity_logs`?/i', $sql)) {
            ++$this->auditInserts;
            $fault = $_SERVER['HTTP_X_UPLOAD_OUTCOME'];
            if ($fault === 'precommit' || ($fault === 'precommit-pair' && $this->auditInserts === 2)) {
                file_put_contents(WRITEPATH . 'precommit', (string) $this->auditInserts);
                throw new RuntimeException('Synthetic precommit failure');
            }
        }
        return $result;
    }

    public function transCommit(): bool
    {
        // Resolve the moved filenames while even a subsequently rolled-back row is visible.
        if ($this->auditInserts && $this->insertIds) {
            $rows = $this->table('file_attachments')->select('id, file_name')
                ->whereIn('id', $this->insertIds)->get()->getResultArray();
            file_put_contents(WRITEPATH . 'upload-names', json_encode(array_column($rows, 'file_name', 'id'), JSON_THROW_ON_ERROR));
        }
        if ($this->auditInserts && $_SERVER['HTTP_X_UPLOAD_OUTCOME'] === 'unconfirmed') {
            return false;
        }
        $ok = parent::transCommit();
        if ($ok && $this->auditInserts && $_SERVER['HTTP_X_UPLOAD_OUTCOME'] === 'lost') {
            throw new RuntimeException('Synthetic acknowledgement loss');
        }
        return $ok;
    }
}

final class UploadOutcomeDatabase extends \Config\Database
{
    public static function install(): void
    {
        static::$instances['tests'] = new UploadConnection(config('Database')->tests);
    }
}

UploadOutcomeDatabase::install();
verifyProviderCopy();
