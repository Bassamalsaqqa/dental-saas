<?php

namespace App\Services;

/**
 * An exact comparison of the row the user reviewed with the row locked for a command.
 * Model joins append presentation labels. Keep foreign keys and stored name snapshots.
 */
final class ClinicalActionRevision
{
    private const JOINED = [
        'patient_number', 'first_name', 'last_name', 'phone', 'email', 'date_of_birth', 'gender',
        'creator_first_name', 'creator_last_name',
    ];

    public static function forRecord(
        string $kind, array $record, ?array $procedure = null, ?array $usage = []
    ): string {
        $record = array_diff_key($record, array_flip(self::JOINED));
        ksort($record, SORT_STRING);
        if ($procedure !== null) ksort($procedure, SORT_STRING);
        // Usage can be recorded independently. Its display order is not an edit.
        $materials = [];
        foreach ($usage ?? [] as $row) {
            ksort($row, SORT_STRING);
            $materials[(string) $row['id']] = $row;
        }
        ksort($materials, SORT_STRING);
        // updated_at alone misses concurrent edits in the same second.
        return hash('sha256', serialize([$kind, $record, $procedure, $usage === null ? null : $materials]));
    }

    public static function check(
        mixed $expected, string $kind, array $locked, ?array $procedure = null, ?array $usage = []
    ): void {
        if (!is_string($expected) || !hash_equals(self::forRecord($kind, $locked, $procedure, $usage), $expected)) {
            throw new ClinicalRecordChanged();
        }
    }
}
