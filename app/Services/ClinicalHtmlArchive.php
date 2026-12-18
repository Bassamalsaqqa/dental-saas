<?php

namespace App\Services;

use App\Models\FileAttachmentModel;
use RuntimeException;

final class ClinicalHtmlArchive
{
    public function __construct(private StorageService $storage) {}

    /** @return array{html:string, id:int} */
    public function deliver(string $key, int $clinic, int $actor, string $entity, int $id, string $purpose,
        string $name, array $context, callable $render): array
    {
        $sessionKey = $entity === 'examination' ? 'exam_print_requests' : 'chart_output_requests';
        $scope = ['clinic_id' => $clinic, 'created_by' => $actor, 'entity_type' => $entity,
            'entity_id' => $id, 'purpose' => $purpose, 'mime_type' => 'text/html'];
        $identity = $scope + $context;
        $claims = session()->get($sessionKey) ?? [];
        // The first-party session lock serializes claims. Leave uncertain attempts pending.
        $fresh = !array_key_exists($key, $claims);
        if ($fresh) {
            $claims[$key] = ['identity' => $identity];
            session()->set($sessionKey, $claims);
            $html = $render();
            $saved = $this->storage->storeExport($html, $name, 'text/html', $clinic, $entity, $id, $purpose);
            $claims[$key] += ['id' => (int) $saved['id'], 'digest' => hash('sha256', $html), 'path' => $saved['file_path']];
        }
        $claim = $claims[$key];
        if ($claim['identity'] !== $identity || empty($claim['id'])) {
            throw new RuntimeException('Unconfirmed print request.');
        }
        $file = (new FileAttachmentModel())->where($scope)->find($claim['id']);
        if (!$file || $file['file_path'] !== $claim['path']
            || !preg_match("~^clinic_{$clinic}/[a-f0-9]{32}_" . preg_quote($name, '~') . '$~D',
                str_replace(DIRECTORY_SEPARATOR, '/', $file['file_path']))) {
            throw new RuntimeException('Print attachment unavailable.');
        }
        $path = $this->storage->exportDirectory($clinic) . DIRECTORY_SEPARATOR . basename($file['file_path']);
        $bytes = !is_link($path) && is_file($path) ? file_get_contents($path) : false;
        if ($bytes === false || !hash_equals($claim['digest'], hash('sha256', $bytes))) {
            throw new RuntimeException('Print attachment unverified.');
        }
        if ($fresh) {
            session()->set($sessionKey, $claims);
        }
        return ['html' => $bytes, 'id' => $claim['id']];
    }
}
