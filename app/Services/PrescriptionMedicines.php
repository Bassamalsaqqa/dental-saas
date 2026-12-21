<?php

namespace App\Services;

final class PrescriptionMedicines
{
    /** Read only the values belonging to this medicine, including an explicitly saved zero. */
    public static function display(array $medicine, string $field): string
    {
        $value = $medicine[$field] ?? null;
        return is_scalar($value) && trim((string) $value) !== '' ? (string) $value : '—';
    }

    public static function status(array $row): string
    {
        $status = strtolower(trim((string) ($row['status'] ?? '')));
        return in_array($status, ['active', 'expired', 'cancelled', 'pending'], true)
            ? lang('Prescription.status_' . $status) : lang('UI.patientUnknown');
    }

    /** Preserve saved order, including collections with gaps after row removal. */
    public static function rows(array $prescription): array
    {
        $raw = (string) ($prescription['medication_name'] ?? '');
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return $raw === '' ? [] : [[
                'name' => $raw,
                'dosage' => $prescription['dosage'] ?? '',
                'frequency' => $prescription['frequency'] ?? '',
                'duration' => $prescription['duration'] ?? '',
            ]];
        }

        if (isset($decoded['name'])) {
            return [$decoded];
        }

        return array_map(static fn ($row) => is_array($row) ? $row : ['name' => $row], array_values($decoded));
    }
}
