<?php

namespace App\Services;

use App\Models\FileAttachmentModel;
use RuntimeException;

final class ExaminationPrintArchive
{
    public function __construct(private StorageService $storage) {}

    public function deliver(string $key, int $clinic, int $actor, array $exam, callable $render): string
    {
        $id = (int) $exam['id'];
        $scope = ['clinic_id' => $clinic, 'created_by' => $actor, 'entity_type' => 'examination',
            'entity_id' => $id, 'purpose' => 'exam_print', 'mime_type' => 'text/html'];
        $identity = $scope + ['patient_id' => (int) $exam['patient_id']];
        $claims = session()->get('exam_print_requests') ?? [];
        // The first-party session lock serializes claims. Leave uncertain attempts pending.
        $fresh = !array_key_exists($key, $claims);
        if ($fresh) {
            $claims[$key] = ['identity' => $identity];
            session()->set('exam_print_requests', $claims);
            $html = $render();
            $saved = $this->storage->storeExport($html, "exam_$id.html", 'text/html', $clinic, 'examination', $id, 'exam_print');
            $claims[$key] += ['id' => (int) $saved['id'], 'digest' => hash('sha256', $html), 'path' => $saved['file_path']];
        }
        $claim = $claims[$key];
        if ($claim['identity'] !== $identity || empty($claim['id'])) {
            throw new RuntimeException('Unconfirmed print request.');
        }
        $file = (new FileAttachmentModel())->where($scope)->find($claim['id']);
        if (!$file || $file['file_path'] !== $claim['path']
            || !preg_match("~^clinic_{$clinic}/[a-f0-9]{32}_exam_{$id}\\.html$~D", $file['file_path'])) {
            throw new RuntimeException('Print attachment unavailable.');
        }
        $path = $this->storage->exportDirectory($clinic) . DIRECTORY_SEPARATOR . basename($file['file_path']);
        $bytes = !is_link($path) && is_file($path) ? file_get_contents($path) : false;
        if ($bytes === false || !hash_equals($claim['digest'], hash('sha256', $bytes))) {
            throw new RuntimeException('Print attachment unverified.');
        }
        if ($fresh) {
            session()->set('exam_print_requests', $claims);
        }
        return $bytes;
    }
}
