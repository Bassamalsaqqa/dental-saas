<?php

namespace App\Services;

final class PrescriptionMedicines
{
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
