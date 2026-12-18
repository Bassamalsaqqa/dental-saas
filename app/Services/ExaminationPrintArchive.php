<?php

namespace App\Services;

final class ExaminationPrintArchive
{
    public function __construct(private StorageService $storage) {}

    public function deliver(string $key, int $clinic, int $actor, array $exam, callable $render): string
    {
        $id = (int) $exam['id'];
        return (new ClinicalHtmlArchive($this->storage))->deliver($key, $clinic, $actor, 'examination',
            $id, 'exam_print', "exam_$id.html", ['patient_id' => (int) $exam['patient_id']], $render)['html'];
    }
}
