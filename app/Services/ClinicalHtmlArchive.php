<?php

namespace App\Services;

use App\Models\FileAttachmentModel;
use RuntimeException;

final class ClinicalHtmlArchive
{
    public function __construct(private StorageService $storage) {}

    public static function mandatory(string $entity, string $purpose): bool
    {
        // Authorization and delivery must classify historical metadata identically.
        $entity = strtolower(trim($entity));
        $purpose = strtolower(trim($purpose));
        return ($entity === 'examination' && $purpose === 'exam_print')
            || ($entity === 'patient' && in_array($purpose, ['odontogram_export', 'odontogram_pdf', 'odontogram_pdf_download'], true));
    }

    public function verifiedBytes(array $file): string
    {
        $clinic = (int) $file['clinic_id'];
        $name = $file['file_name'];
        $hash = (string) $file['file_hash'];
        if (!empty($file['deleted_at']) || !preg_match('/^(?:[0-9a-f]{32}|[0-9a-f]{64})$/D', $hash)
            || !is_string($name) || $name === '' || strpbrk($name, "/\\\0") !== false
            || $file['file_path'] !== "clinic_$clinic" . DIRECTORY_SEPARATOR . $name) {
            throw new RuntimeException('Invalid clinical archive metadata.');
        }
        $path = $this->storage->exportDirectory($clinic) . DIRECTORY_SEPARATOR . $name;
        $bytes = !is_link($path) && is_file($path) ? file_get_contents($path) : false;
        if ($bytes === false || $bytes === '' || strlen($bytes) !== (int) $file['file_size']
            || !hash_equals($hash, hash(strlen($hash) === 32 ? 'md5' : 'sha256', $bytes))) {
            throw new RuntimeException('Clinical archive unavailable.');
        }
        return $bytes;
    }

    /** @return array{html:string, id:int} */
    public function deliver(string $key, int $clinic, int $actor, string $entity, int $id, string $purpose,
        string $name, array $context, callable $render): array
    {
        if (!self::mandatory($entity, $purpose) || $clinic <= 0 || $actor <= 0
            || (int) session('active_clinic_id') !== $clinic || (int) session('user_id') !== $actor) {
            throw new RuntimeException('Unconfirmed print request.');
        }
        $feature = (new PlanGuard())->assertFeature($clinic, 'exports.enabled');
        if (($feature['allowed'] ?? false) !== true) {
            throw new RuntimeException('Export unavailable.');
        }
        $sessionKey = $entity === 'examination' ? 'exam_print_requests' : 'chart_output_requests';
        $scope = ['clinic_id' => $clinic, 'created_by' => $actor, 'entity_type' => $entity,
            'entity_id' => $id, 'purpose' => $purpose, 'mime_type' => 'text/html'];
        $identity = $scope + $context;
        $claims = session()->get($sessionKey) ?? [];
        // The first-party session lock serializes claims. Leave uncertain attempts pending.
        if (!array_key_exists($key, $claims)) {
            $claims[$key] = ['identity' => $identity];
            session()->set($sessionKey, $claims);
            $html = $render();
            $saved = $this->storage->storeExport($html, $name, 'text/html', $clinic, $entity, $id, $purpose);
            // Publication compared this exact buffer to the active row and private file before retention.
            $claims[$key] += ['id' => (int) $saved['id'], 'digest' => hash('sha256', $html), 'path' => $saved['file_path']];
            session()->set($sessionKey, $claims);
            return ['html' => $html, 'id' => $claims[$key]['id']];
        }
        $claim = $claims[$key];
        if ($claim['identity'] !== $identity || empty($claim['id'])) {
            throw new RuntimeException('Unconfirmed print request.');
        }
        $file = (new FileAttachmentModel())->where($scope)->find($claim['id']);
        if (!$file || $file['original_name'] !== $name || $file['file_path'] !== $claim['path']
            || !preg_match("~^clinic_{$clinic}/[a-f0-9]{32}_" . preg_quote($name, '~') . '$~D',
                str_replace(DIRECTORY_SEPARATOR, '/', $file['file_path']))) {
            throw new RuntimeException('Print attachment unavailable.');
        }
        $bytes = $this->verifiedBytes($file);
        if (!hash_equals($claim['digest'], hash('sha256', $bytes))) {
            throw new RuntimeException('Print attachment unverified.');
        }
        if (ExaminationError::outputBlocked(db_connect(), $clinic, $entity, $id, $purpose, $name)) {
            throw new RuntimeException('Examination no longer printable.');
        }
        return ['html' => $bytes, 'id' => $claim['id']];
    }
}
