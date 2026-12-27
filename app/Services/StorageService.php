<?php

namespace App\Services;

use App\Libraries\PatientAttachmentReview;
use App\Libraries\RecordRevision;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Database\BaseConnection;
use App\Models\FileAttachmentModel;
use App\Services\PlanGuard;

class StorageService
{
    protected $attachmentModel;
    protected $basePath;
    protected $planGuard;
    private \CodeIgniter\Database\BaseConnection $exportDb;

    public function __construct(?BaseConnection $db = null)
    {
        $this->exportDb = $db ?? db_connect();
        $this->attachmentModel = new FileAttachmentModel($this->exportDb);
        $this->basePath = WRITEPATH . 'uploads';
        $this->planGuard = new PlanGuard($this->exportDb);
    }

    /**
     * Store a file in a tenant-isolated directory
     */
    public function store($file, $clinicId, $entityType = null, $entityId = null, $purpose = null, array $options = [])
    {
        $db = $this->exportDb;
        if ($db->transDepth !== 0 || !$db->transStatus() || !$db->transBegin()) {
            throw new \RuntimeException('Standalone upload transaction unavailable.');
        }
        $undo = null;
        try {
            $this->lockUploadClinic($db, (int) $clinicId);
            try {
                $row = $this->storeInTransaction($db, $file, $clinicId, $entityType, $entityId, $purpose, $options, $undo);
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $denied) {
                // Preserve a pre-move PlanGuard denial audit.
                if (!$undo && $db->transStatus()) {
                    $this->commitReportAdmission($db, 'upload denial');
                }
                throw $denied;
            }
            if ($db->transDepth !== 1 || !$db->transStatus()) {
                throw new \RuntimeException('Upload publication unconfirmed.');
            }
            $undo = null;
            $this->commitReportAdmission($db, 'upload');
            return $row;
        } finally {
            if ($db->transDepth === 1 && $db->transRollback() && $undo) {
                $undo();
            }
        }
    }

    /** Call immediately after begin, before any consistent read or child lock. */
    public function lockUploadClinic(BaseConnection $db, int $clinic): void
    {
        $this->requireUploadOwner($db);
        if (!$db->query('SELECT id FROM clinics WHERE id = ? FOR UPDATE', [$clinic])->getRow()) {
            throw new \RuntimeException('Upload clinic unavailable.');
        }
    }

    private function requireUploadOwner(BaseConnection $db): void
    {
        if (!$db->connID || $db->connID !== $this->exportDb->connID || $db->transDepth !== 1
            || $this->exportDb->transDepth !== 1 || !$db->transStatus() || !$this->exportDb->transStatus()) {
            throw new \RuntimeException('Upload requires the owning transaction.');
        }
    }

    /** Caller holds the clinic lock and owns commit, rollback and compensation. */
    public function storeInTransaction(BaseConnection $db, $file, $clinicId, $entityType, $entityId, $purpose,
        array $options, ?\Closure &$undo = null)
    {
        $this->requireUploadOwner($db);
        if (!$file->isValid()) {
            throw new \RuntimeException($file->getErrorString() . '(' . $file->getError() . ')');
        }

        if ($purpose && in_array($purpose, ['attachment', 'check_scan'], true)) {
            $feature = $this->planGuard->assertFeature($clinicId, 'attachments.enabled', [
                'entity_type' => $entityType,
                'entity_id' => $entityId
            ]);

            if ($feature === false || ($feature['allowed'] ?? true) === false) {
                throw new \RuntimeException('Attachments denied.');
            }
            $limitMb = $this->planGuard->getLimitValue($clinicId, 'attachments_max_file_mb', 5);
            if ((int) $limitMb !== -1) {
                if (!is_numeric($limitMb) || (int) $limitMb <= 0) {
                    $limitMb = 5;
                }

                $maxBytes = (int) $limitMb * 1024 * 1024;
                if ((int) $file->getSize() > $maxBytes) {
                    throw new \RuntimeException('Attachment exceeds maximum allowed size.');
                }
            }
        }

        // Enforce storage quota before persistence
        try {
            $admission = $this->planGuard->assertQuota($clinicId, 'storage_gb', (int) $file->getSize(), [
                'entity_type' => $entityType,
                'entity_id' => $entityId,
            ]);
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $error) {
            if (isset($options['onQuotaDenied'])) {
                $options['onQuotaDenied']($error);
            }
            throw $error;
        }
        if ($admission === false || ($admission['allowed'] ?? true) === false) {
            throw new \RuntimeException('Upload denied.');
        }
        $tenantPath = 'clinic_' . $clinicId;
        $uploadPath = $this->exportDirectory((int) $clinicId, true);

        $mimeType = (string) $file->getMimeType();
        $fileSize = (int) $file->getSize();
        $originalName = $options['display_name'] ?? $file->getClientName();

        $newName = $file->getRandomName();
        if (!$file->move($uploadPath, $newName)) {
            throw new \RuntimeException('Upload move failed.');
        }
        $newName = $file->getName();
        $path = $uploadPath . DIRECTORY_SEPARATOR . $newName;
        $undo = $this->rollbackCleanup((int) $clinicId, $path, lstat($path));
        if (isset($options['onMoved'])) {
            $options['onMoved']($path, $undo);
        }

        $data = [
            'clinic_id'     => $clinicId,
            'file_name'     => $newName,
            'original_name' => $originalName,
            'file_path'     => $tenantPath . DIRECTORY_SEPARATOR . $newName,
            'mime_type'     => $mimeType,
            'file_size'     => $fileSize,
            'entity_type'   => $entityType,
            'entity_id'     => $entityId,
            'purpose'       => $purpose,
            'created_by'    => session()->get('user_id')
        ];

        $id = $this->attachmentModel->insert($data);
        
        $stored = $id ? $this->attachmentModel->find($id) : null;
        if (!$stored || array_diff_assoc($data, $stored)) {
            throw new \RuntimeException('Upload metadata unavailable.');
        }
        return $stored;
    }

    /** Only invoke after a confirmed rollback, before any commit attempt. */
    private function rollbackCleanup(int $clinic, string $path, array|false $identity): \Closure
    {
        // Pin the inode so unlink/recreate cannot recycle its number before rollback.
        $handle = @fopen($path, 'rb');
        return function () use ($clinic, $path, $identity, $handle): void {
            try {
                $dir = $this->exportDirectory($clinic);
                $current = @lstat($path);
                $pinned = is_resource($handle) ? fstat($handle) : false;
                if ($current && (!$identity || !$pinned || $pinned['dev'] !== $identity['dev']
                    || $pinned['ino'] !== $identity['ino'] || dirname($path) !== $dir || realpath($path) !== $path
                    || $current['dev'] !== $identity['dev'] || $current['ino'] !== $identity['ino']
                    || !@unlink($path))) {
                    throw new \RuntimeException();
                }
            } catch (\Throwable) {
                log_message('error', 'Private file rollback cleanup failed.');
            }
        };
    }

    /**
     * Resolve the clinic directory beneath the trusted upload root for export and replay.
     */
    public function exportDirectory(int $clinicId, bool $create = false): string
    {
        $tenant = 'clinic_' . $clinicId;
        $path = $this->basePath . DIRECTORY_SEPARATOR . $tenant;
        clearstatcache(true);
        if ($clinicId <= 0 || is_link($this->basePath) || is_link($path)
            || ($create && !is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path))) {
            throw new \RuntimeException('Export directory unavailable.');
        }
        $root = realpath($this->basePath);
        $actual = realpath($path);
        $expected = $root . DIRECTORY_SEPARATOR . $tenant;
        if (!$root || !$actual || !is_dir($path)
            || (PHP_OS_FAMILY === 'Windows' ? strcasecmp($actual, $expected) !== 0 : $actual !== $expected)) {
            throw new \RuntimeException('Export directory mismatch.');
        }
        return $actual;
    }

    public function storeExport($content, $fileName, $mimeType, $clinicId, $entityType = null, $entityId = null, $purpose = null)
    {
        // Enforce Plan Limits (P5-10)
        $clinical = ClinicalHtmlArchive::mandatory((string) $entityType, (string) $purpose);
        $feature = $this->planGuard->assertFeature($clinicId, 'exports.enabled');
        if ($feature === false || ($feature['allowed'] ?? true) === false) {
            throw new \RuntimeException('Export denied.');
        }

        // Share the clinic lock with staged reports. A storage or publication failure
        // must not refund the independently committed monthly admission.
        $db = $this->exportDb;
        $blocked = static fn() => ExaminationError::outputBlocked($db, (int)$clinicId, (string)$entityType,
            (int)$entityId, (string)$purpose, (string)$fileName, true);
        $charge = $this->beginReportAdmission($db, $clinicId, 'exports', 1, [], $blocked);
        $this->commitReportAdmission($db, 'charge');
        $this->beginReportAdmission($db, $clinicId, 'storage_gb', strlen($content), [
            'entity_type' => $entityType, 'entity_id' => $entityId, 'purpose' => $purpose,
        ], $blocked, $charge);
        $undo = null;
        try {
            $row = $this->writeExport($content, $fileName, $mimeType, $clinicId, $entityType, $entityId, $purpose, $clinical, $undo);
            if ($db->transDepth !== 1 || !$db->transStatus()) {
                throw new \RuntimeException('Export publication unconfirmed.');
            }
            $undo = null; // Never remove bytes after an attempted commit.
            $this->commitReportAdmission($db, 'publication');
            return $row;
        } finally {
            if ($db->transDepth > 0) {
                if ($db->transDepth !== 1 || !$db->transRollback()) {
                    throw new \RuntimeException('Export rollback unconfirmed.');
                }
                if ($undo) {
                    $undo();
                }
            }
        }
    }

    private function writeExport($content, $fileName, $mimeType, $clinicId, $entityType, $entityId, $purpose, bool $clinical, ?\Closure &$undo)
    {
        $tenantPath = 'clinic_' . $clinicId;
        $uploadPath = $this->exportDirectory((int) $clinicId, true);
        if (!is_string($fileName) || $fileName === '' || strpbrk($fileName, "/\\\0") !== false) {
            throw new \RuntimeException('Invalid export name.');
        }
        $fileHash = ($clinical || RecordPrintScope::applies((string) $purpose)) ? hash('sha256', $content) : md5($content);
        $uniqueName = bin2hex(random_bytes(16)) . '_' . $fileName;
        $fullPath = $uploadPath . DIRECTORY_SEPARATOR . $uniqueName;
        if ($clinical) {
            $mask = umask(0077);
            try {
                $stream = fopen($fullPath, 'xb');
            } finally {
                umask($mask);
            }
        } else {
            $stream = fopen($fullPath, 'xb');
        }
        if (!$stream) {
            throw new \RuntimeException('Export creation failed.');
        }
        try {
            $undo = $this->rollbackCleanup((int) $clinicId, $fullPath, fstat($stream));
            if (fwrite($stream, $content) !== strlen($content) || !fflush($stream)) {
                throw new \RuntimeException('Export artifact could not be fully persisted.');
            }
        } finally {
            fclose($stream);
        }

        $data = [
            'clinic_id'     => $clinicId,
            'file_name'     => $uniqueName,
            'original_name' => $fileName,
            'file_path'     => $tenantPath . DIRECTORY_SEPARATOR . $uniqueName,
            'mime_type'     => $mimeType,
            'file_size'     => strlen($content),
            'entity_type'   => $entityType,
            'entity_id'     => $entityId,
            'purpose'       => $purpose,
            'file_hash'     => $fileHash,
            'created_by'    => session()->get('user_id') ?? 0
        ];

        if ($clinical) {
            return $this->publishClinical($data, $content);
        }
        $id = $this->attachmentModel->insert($data);
        if (!$id) { throw new \RuntimeException('Export metadata could not be persisted.'); }
        $attachment = $this->attachmentModel->find($id);
        if (!$attachment || array_diff_assoc($data, $attachment)
            || hash_file('sha256', $fullPath) !== hash('sha256', $content)) {
            throw new \RuntimeException('Persisted export unavailable.');
        }

        // Enforce retention policy after successful persistence
        if ($entityType && $entityId && $purpose) {
            $retentionService = new RetentionService($this->exportDb);
            $retentionService->enforcePolicy($clinicId, $entityType, $entityId, $purpose);
        }
        
        return $attachment;
    }

    // The caller owns the capacity lock until verification and retention complete.
    private function publishClinical(array $data, string $content): array
    {
        $db = $this->exportDb;
        $clinic = (int) $data['clinic_id'];
        $model = new FileAttachmentModel($db);
        $id = $model->insert($data);
        $row = $id ? $model->where('clinic_id', $clinic)->find($id) : null;
        if (!$row || array_diff_assoc($data, $row)
            || (new ClinicalHtmlArchive($this))->verifiedBytes($row) !== $content) {
            throw new \RuntimeException('Archive publication unverified.');
        }
        (new RetentionService($db))->enforcePolicy($clinic, $data['entity_type'], $data['entity_id'], $data['purpose']);
        $active = $model->where('clinic_id', $clinic)->find($id);
        if (!$active || array_diff_assoc($data, $active)) {
            throw new \RuntimeException('Archive publication unconfirmed.');
        }
        return $row;
    }

    private function writeReportSnapshot(\CodeIgniter\Database\BaseConnection $db, $stream, \Generator $chunks): array
    {
        if ($db->transDepth !== 0 || !$db->transStatus()
            || !$db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY')
            || !$db->transBegin()) {
            throw new \RuntimeException('Report snapshot unavailable.');
        }
        try {
            $bytes = 0;
            $hash = hash_init('md5');
            $digest = hash_init('sha256');
            foreach ($chunks as $chunk) {
                $length = strlen($chunk);
                for ($offset = 0; $offset < $length; $offset += $written) {
                    $written = fwrite($stream, substr($chunk, $offset));
                    if (!$written) {
                        throw new \RuntimeException('Report write failed.');
                    }
                }
                hash_update($hash, $chunk);
                hash_update($digest, $chunk);
                $bytes += $length;
            }
            if (!$db->transStatus() || !$db->transCommit()) {
                throw new \RuntimeException('Report snapshot failed.');
            }
            return [$bytes, hash_final($hash), hash_final($digest)];
        } finally {
            if ($db->transDepth > 0) {
                $db->transRollback();
            }
        }
    }

    /** On success the caller owns the transaction until charge or publication commits. */
    private function beginReportAdmission(\CodeIgniter\Database\BaseConnection $db, int $clinicId,
        string $metric, int $delta, array $meta = [], ?callable $blocked = null, ?array $charge = null): ?array
    {
        if ($db->transDepth !== 0 || !$db->transStatus() || !$db->transBegin()) {
            throw new \RuntimeException('Report admission unavailable.');
        }
        try {
            // Lock before the first consistent read, even when the usage row does not exist yet.
            if (!$db->query('SELECT id FROM clinics WHERE id = ? FOR UPDATE', [$clinicId])->getRow()) {
                throw new \RuntimeException('Report clinic unavailable.');
            }
            // A wrong-file correction can win the clinic lock between admission and publication.
            if ($blocked && $blocked()) {
                if (isset($charge['usage_id'])) {
                    // Undo only this metered admission, even across a month boundary. Unlimited plans never charged.
                    $released = $db->table('plan_usage')->where([
                        'id'=>$charge['usage_id'], 'clinic_id'=>$clinicId, 'metric_key'=>'exports',
                        'period_start'=>$charge['period_start'], 'metric_value >'=>0,
                    ])->decrement('metric_value', 1);
                    if (!$released || $db->affectedRows() !== 1 || !$db->transStatus()) {
                        throw new \RuntimeException('Export usage release unconfirmed.');
                    }
                    $this->commitReportAdmission($db, 'release');
                }
                throw new \RuntimeException('Examination no longer printable.');
            }
            try {
                $result = $this->planGuard->assertQuota($clinicId, $metric, $delta, $meta);
                if ($result === false || ($result['allowed'] ?? true) === false) {
                    throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
                }
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $denial) {
                // PlanGuard writes the denial audit on this connection.
                if (!$db->transStatus() || !$db->transCommit()) {
                    throw new \RuntimeException('Report denial audit unconfirmed.', 0, $denial);
                }
                throw $denial;
            }
            if (!$db->transStatus()) {
                throw new \RuntimeException('Report quota check failed.');
            }
            return is_array($result) ? $result : null;
        } catch (\Throwable $error) {
            if ($db->transDepth > 0) {
                $db->transRollback();
            }
            throw $error;
        }
    }

    private function commitReportAdmission(\CodeIgniter\Database\BaseConnection $db, string $stage): void
    {
        try {
            if (!$db->transCommit()) {
                throw new \RuntimeException("Report {$stage} commit unconfirmed.");
            }
        } finally {
            // Release any surviving lock. A rollback here cannot disprove a lost commit response.
            if ($db->transDepth > 0) {
                $db->transRollback();
            }
        }
    }

    private function reusableReportName(int $clinicId, string $fileName, int $bytes, string $hash, string $digest): ?string
    {
        // Include retained paths. MD5 is only a metadata filter, never proof of content.
        $row = db_connect()->query(
            "SELECT file_name, file_path FROM file_attachments
             WHERE clinic_id = ? AND entity_type = 'report' AND entity_id = 0
               AND file_hash = ? AND file_size = ? AND BINARY original_name = ?
             ORDER BY id DESC LIMIT 1",
            [$clinicId, $hash, $bytes, $fileName]
        )->getRowArray();
        $name = $row['file_name'] ?? '';
        if (!preg_match('/^[a-f0-9]{32}_/', $name) || substr($name, 33) !== basename($fileName)
            || $row['file_path'] !== 'clinic_' . $clinicId . DIRECTORY_SEPARATOR . $name) {
            return null;
        }
        $path = $this->getAbsolutePath($row);
        clearstatcache(true, $path);
        // The retained copy is optional. CI converts filesystem warnings to
        // exceptions if it becomes unavailable between the stat and the read.
        try {
            return !is_link($path) && is_file($path) && is_readable($path)
                && filesize($path) === $bytes && hash_file('sha256', $path) === $digest ? $name : null;
        } catch (\ErrorException) {
            return null;
        }
    }

    /** Only committed attachment metadata makes a private report downloadable. */
    public function storeReport(\Generator $chunks, string $fileName, int $clinicId, string $format, bool $includesFinance = true): array
    {
        $purpose = $includesFinance ? 'report_' . $format : 'report_activity';
        $mime = match ($format) {
            'html' => 'text/html',
            'csv', 'excel' => 'text/csv',
        };
        return $this->storeSnapshot($chunks, $fileName, $clinicId, 'report', $purpose, $mime);
    }

    public function storeFinanceCsv(\Generator $chunks, string $fileName, int $clinicId, string $purpose): array
    {
        if (!in_array($purpose, ['finance_export', 'finance_ledger_export'], true)
            || $fileName === '' || strpbrk($fileName, "/\\\0") !== false) {
            throw new \InvalidArgumentException('Invalid finance export.');
        }
        return $this->storeSnapshot($chunks, $fileName, $clinicId, 'finance', $purpose, 'text/csv');
    }

    private function storeSnapshot(\Generator $chunks, string $fileName, int $clinicId, string $type,
        string $purpose, string $mime): array
    {
        $allowed = $type === 'finance'
            ? $this->planGuard->canExportFinanceCsv($clinicId)
            : $this->planGuard->canExportReport($clinicId, $purpose !== 'report_activity');
        if ($allowed === false) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $tenant = 'clinic_' . $clinicId;
        $directory = $this->exportDirectory($clinicId, true);
        $db = $this->exportDb;
        $name = bin2hex(random_bytes(16)) . '_' . basename($fileName);
        $path = $directory . DIRECTORY_SEPARATOR . $name;
        $stream = fopen($path, 'xb');
        if (!$stream) {
            throw new \RuntimeException('Report creation failed.');
        }
        $identity = fstat($stream);
        $remove = true;
        try {
            try {
                if (!$identity || !chmod($path, 0600)) {
                    throw new \RuntimeException('Report permissions failed.');
                }
                [$bytes, $hash, $digest] = $this->writeReportSnapshot($db, $stream, $chunks);
                if (!$bytes || !fflush($stream) || !fsync($stream) || fstat($stream)['size'] !== $bytes) {
                    throw new \RuntimeException('Incomplete report.');
                }
            } finally {
                if (!fclose($stream)) {
                    throw new \RuntimeException('Report close failed.');
                }
            }

            // A later storage denial or metadata failure must not refund a monthly use.
            $this->beginReportAdmission($db, $clinicId, 'exports', 1);
            $this->commitReportAdmission($db, 'charge');
            $entity = ['entity_type'=>$type, 'entity_id'=>0, 'purpose'=>$purpose];
            $this->beginReportAdmission($db, $clinicId, 'storage_gb', $bytes, $entity);
            try {
                $reuse = $type === 'report'
                    ? $this->reusableReportName($clinicId, $fileName, $bytes, $hash, $digest)
                    : null;
                // Only a newly referenced file needs preservation on uncertain commit.
                $remove = $reuse !== null;
                $name = $reuse ?? $name;
                $id = $this->attachmentModel->insert($entity + [
                    'clinic_id'=>$clinicId, 'file_name'=>$name, 'original_name'=>$fileName,
                    'file_path'=>$tenant . DIRECTORY_SEPARATOR . $name, 'mime_type'=>$mime,
                    'file_size'=>$bytes, 'file_hash'=>$hash, 'created_by'=>session()->get('user_id') ?? 0,
                ]);
                $attachment = $id ? $this->attachmentModel->find($id) : null;
                if (!$attachment || !$db->transStatus()) {
                    throw new \RuntimeException('Report metadata unavailable.');
                }
            } catch (\Throwable $error) {
                $remove = $db->transRollback() || $remove;
                throw $error;
            }
            $this->commitReportAdmission($db, 'metadata');
            return $attachment;
        } finally {
            clearstatcache(true, $path);
            $current = $remove ? @lstat($path) : false;
            if ($current && (!$identity || $current['dev'] !== $identity['dev']
                || $current['ino'] !== $identity['ino'] || !@unlink($path))) {
                log_message('error', 'Private report cleanup failed.');
            }
        }
    }

    /**
     * Get the absolute path for a file attachment
     */
    public function getAbsolutePath($attachment)
    {
        return $this->basePath . DIRECTORY_SEPARATOR . $attachment['file_path'];
    }

    public function retireLogo(BaseConnection $db, int $clinic, int $id): void
    {
        $this->requireUploadOwner($db);
        $logo = $this->attachmentModel->where('clinic_id', $clinic)->find($id);
        if (!$logo || $logo['entity_type'] !== 'logo' || $logo['entity_id'] !== null || $logo['purpose'] !== null) {
            return;
        }
        if (!$this->attachmentModel->delete($id) || $db->affectedRows() !== 1) {
            throw new \RuntimeException('Logo retirement unconfirmed.');
        }
    }

    /** Caller holds the clinic and patient locks and must audit the returned name before commit. */
    public function retirePatientAttachment(BaseConnection $db, int $clinic, int $patient, int $id, string $reviewed): string
    {
        $this->requireUploadOwner($db);
        $files = $db->escapeIdentifiers($db->prefixTable('file_attachments'));
        $contracts = $db->escapeIdentifiers($db->prefixTable('treatment_contracts'));
        $fields = implode(', ', PatientAttachmentReview::FIELDS);
        $row = $db->query("SELECT $fields FROM $files
            WHERE clinic_id = ? AND id = ? AND entity_id = ? AND deleted_at IS NULL
              AND BINARY entity_type = 'patient' AND BINARY purpose = 'attachment'
              AND NOT EXISTS (SELECT 1 FROM $contracts WHERE clinic_id = ? AND signed_attachment_id = ?)
            FOR UPDATE", [$clinic, $id, $patient, $clinic, $id])->getRowArray();
        if (!$row) {
            throw new PageNotFoundException('Attachment not found');
        }
        RecordRevision::check($reviewed, PatientAttachmentReview::revision($row));
        $removed = $this->attachmentModel->where('clinic_id', $clinic)
            ->where('entity_type', 'patient')->where('entity_id', $patient)
            ->where('purpose', 'attachment')->delete($id);
        if (!$removed || $db->affectedRows() !== 1) {
            throw new \RuntimeException('Patient attachment retirement unconfirmed.');
        }
        return $row['original_name'];
    }

    /**
     * Retire attachment visibility; physical evidence requires an approved purge policy.
     */
    public function delete($attachmentId, $clinicId)
    {
        $attachment = $this->attachmentModel
            ->where('clinic_id', $clinicId)
            ->find($attachmentId);

        if (!$attachment) {
            return false;
        }

        if (($attachment['entity_type'] ?? '') === 'contract') {
            throw new \DomainException('Contract evidence cannot be deleted through generic attachment storage.');
        }
        // The model soft-deletes metadata. Retained bytes still count toward quota.
        return $this->attachmentModel->delete($attachmentId);
    }
}
