<?php

namespace App\Services;

final class RecordPrintScope
{
    public static function applies(string $purpose): bool
    {
        return in_array(strtolower(trim($purpose)), ['treatment_print', 'usage_print'], true);
    }

    // Compare the entire first line with freshly authorized IDs. Never parse narrative HTML.
    public static function header(int $clinic, string $entity, int $id, string $purpose, array $row): ?string
    {
        $entity = strtolower(trim($entity));
        $purpose = strtolower(trim($purpose));
        if ($clinic <= 0 || $id <= 0 || (int) ($row['id'] ?? 0) !== $id || (int) ($row['clinic_id'] ?? 0) !== $clinic) {
            return null;
        }
        if ($entity === 'treatment' && $purpose === 'treatment_print') {
            $treatment = $id;
            $patient = (int) $row['patient_id'];
        } elseif (in_array($entity, ['inventory_usage', 'inventory'], true) && $purpose === 'usage_print'
            && array_key_exists('treatment_id', $row)) {
            $entity = 'inventory_usage';
            if ($row['treatment_id'] === null) {
                return "<!--record-v1:$clinic:$entity:$id:$purpose:standalone-->\n";
            }
            $treatment = (int) $row['treatment_id'];
            $patient = (int) ($row['linked_patient'] ?? 0);
        } else {
            return null;
        }
        return $treatment > 0 && $patient > 0
            ? "<!--record-v1:$clinic:$entity:$id:$purpose:$treatment:$patient-->\n" : null;
    }
}
