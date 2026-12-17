<?php

namespace App\Services;

use CodeIgniter\Files\File;
use App\Models\FileAttachmentModel;
use App\Services\PlanGuard;

class StorageService
{
    protected $attachmentModel;
    protected $basePath;
    protected $planGuard;

    public function __construct()
    {
        $this->attachmentModel = new FileAttachmentModel();
        $this->basePath = WRITEPATH . 'uploads';
        $this->planGuard = new PlanGuard();
    }

    /**
     * Store a file in a tenant-isolated directory
     */
    public function store($file, $clinicId, $entityType = null, $entityId = null, $purpose = null, array $options = [])
    {
        if (!$file->isValid()) {
            throw new \RuntimeException($file->getErrorString() . '(' . $file->getError() . ')');
        }

        if ($purpose && in_array($purpose, ['attachment', 'check_scan'], true)) {
            $this->planGuard->assertFeature($clinicId, 'attachments.enabled', [
                'entity_type' => $entityType,
                'entity_id' => $entityId
            ]);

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
        $this->planGuard->assertQuota($clinicId, 'storage_gb', (int) $file->getSize(), [
            'entity_type' => $entityType,
            'entity_id' => $entityId,
        ]);

        $tenantPath = 'clinic_' . $clinicId;
        $uploadPath = $this->basePath . DIRECTORY_SEPARATOR . $tenantPath;

        if (!is_dir($uploadPath)) {
            mkdir($uploadPath, 0755, true);
        }

        $mimeType = (string) $file->getMimeType();
        $fileSize = (int) $file->getSize();
        $originalName = $options['display_name'] ?? $file->getClientName();

        $newName = $file->getRandomName();
        $file->move($uploadPath, $newName);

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
        
        return $this->attachmentModel->find($id);
    }

    /**
     * Store an export artifact (content-based) in a tenant-isolated directory
     */
    public function storeExport($content, $fileName, $mimeType, $clinicId, $entityType = null, $entityId = null, $purpose = null)
    {
        // Enforce Plan Limits (P5-10)
        $this->planGuard->assertFeature($clinicId, 'exports.enabled');
        $this->planGuard->assertQuota($clinicId, 'exports', 1);
        $this->planGuard->assertQuota($clinicId, 'storage_gb', (int) strlen($content), [
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'purpose' => $purpose,
        ]);

        $tenantPath = 'clinic_' . $clinicId;
        $uploadPath = $this->basePath . DIRECTORY_SEPARATOR . $tenantPath;

        if (!is_dir($uploadPath)) {
            mkdir($uploadPath, 0755, true);
        }

        $fileHash = md5($content);
        // A failed reprint must never truncate an earlier attachment with identical bytes.
        $prefix = in_array($purpose, ['appointment_print', 'prescription_print'], true)
            ? bin2hex(random_bytes(16)) : $fileHash;
        $uniqueName = $prefix . '_' . $fileName;
        $fullPath = $uploadPath . DIRECTORY_SEPARATOR . $uniqueName;

        // Preserve previous exports until the new artifact and metadata exist.
        if (file_put_contents($fullPath, $content, LOCK_EX) !== strlen($content)) {
            throw new \RuntimeException('Export artifact could not be fully persisted.');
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

        $id = $this->attachmentModel->insert($data);
        if (!$id) { throw new \RuntimeException('Export metadata could not be persisted.'); }
        $attachment = $this->attachmentModel->find($id);
        if (!$attachment) { throw new \RuntimeException('Persisted export metadata is unavailable.'); }

        // Enforce retention policy after successful persistence
        if ($entityType && $entityId && $purpose) {
            $retentionService = new \App\Services\RetentionService();
            $retentionService->enforcePolicy($clinicId, $entityType, $entityId, $purpose);
        }
        
        return $attachment;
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
            foreach ($chunks as $chunk) {
                $length = strlen($chunk);
                for ($offset = 0; $offset < $length; $offset += $written) {
                    $written = fwrite($stream, substr($chunk, $offset));
                    if (!$written) {
                        throw new \RuntimeException('Report write failed.');
                    }
                }
                hash_update($hash, $chunk);
                $bytes += $length;
            }
            if (!$db->transStatus() || !$db->transCommit()) {
                throw new \RuntimeException('Report snapshot failed.');
            }
            return [$bytes, hash_final($hash)];
        } finally {
            if ($db->transDepth > 0) {
                $db->transRollback();
            }
        }
    }

    /** Only committed attachment metadata makes a private report downloadable. */
    public function storeReport(\Generator $chunks, string $fileName, int $clinicId, string $format): array
    {
        $purpose = 'report_' . $format;
        $mime = match ($format) {
            'html' => 'text/html',
            'csv', 'excel' => 'text/csv',
        };
        $this->planGuard->assertFeature($clinicId, 'exports.enabled');
        $tenant = 'clinic_' . $clinicId;
        $directory = $this->basePath . DIRECTORY_SEPARATOR . $tenant;
        if ((!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory))
            || is_link($directory) || is_link($this->basePath)) {
            throw new \RuntimeException('Report directory unavailable.');
        }

        $db = db_connect();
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
                [$bytes, $hash] = $this->writeReportSnapshot($db, $stream, $chunks);
                if (!$bytes || !fflush($stream) || !fsync($stream) || fstat($stream)['size'] !== $bytes) {
                    throw new \RuntimeException('Incomplete report.');
                }
            } finally {
                if (!fclose($stream)) {
                    throw new \RuntimeException('Report close failed.');
                }
            }

            $this->planGuard->assertQuota($clinicId, 'exports', 1);
            $entity = ['entity_type'=>'report', 'entity_id'=>0, 'purpose'=>$purpose];
            $this->planGuard->assertQuota($clinicId, 'storage_gb', $bytes, $entity);
            if ($db->transDepth !== 0 || !$db->transBegin()) {
                throw new \RuntimeException('Report metadata transaction unavailable.');
            }
            // Keep the file if the database cannot confirm rollback or commit.
            $remove = false;
            try {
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
                $remove = $db->transRollback();
                throw $error;
            }
            if (!$db->transCommit()) {
                throw new \RuntimeException('Report metadata commit unconfirmed.');
            }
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
