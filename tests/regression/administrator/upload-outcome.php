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
    private bool $auditInserted = false;

    public function query(string $sql, $binds = null, bool $setEscapeFlags = true, string $queryClass = '')
    {
        $result = parent::query($sql, $binds, $setEscapeFlags, $queryClass);
        if ($result && $this->transDepth === 1 && preg_match('/^INSERT INTO `?file_attachments`?/i', $sql)) {
            file_put_contents(WRITEPATH . 'upload-ids', $this->insertID() . PHP_EOL, FILE_APPEND | LOCK_EX);
        }
        if ($result && $this->transDepth === 1 && preg_match('/^INSERT INTO `?activity_logs`?/i', $sql)) {
            $this->auditInserted = true;
            if ($_SERVER['HTTP_X_UPLOAD_OUTCOME'] === 'precommit') {
                file_put_contents(WRITEPATH . 'precommit', 'audit inserted');
                throw new RuntimeException('Synthetic precommit failure');
            }
        }
        return $result;
    }

    public function transCommit(): bool
    {
        if ($this->auditInserted && $_SERVER['HTTP_X_UPLOAD_OUTCOME'] === 'unconfirmed') {
            return false;
        }
        $ok = parent::transCommit();
        if ($ok && $this->auditInserted && $_SERVER['HTTP_X_UPLOAD_OUTCOME'] === 'lost') {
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
