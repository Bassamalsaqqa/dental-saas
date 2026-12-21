<?php

namespace App\Libraries;

/** The workspace and locked removal must review exactly the same stored fields. */
final class PatientAttachmentReview
{
    private const DISPLAY = ['id', 'created_at', 'mime_type', 'original_name', 'file_size', 'category', 'notes'];
    public const FIELDS = [
        ...self::DISPLAY, 'clinic_id', 'entity_type', 'entity_id', 'purpose', 'created_by', 'updated_at',
        'file_name', 'file_path', 'file_hash',
    ];

    public static function revision(array $row): string
    {
        return RecordRevision::of('patient-attachment', array_intersect_key($row, array_flip(self::FIELDS)));
    }

    /** Keep private storage references out of the view and history data. */
    public static function forWorkspace(array $row): array
    {
        return array_intersect_key($row, array_flip(self::DISPLAY)) + ['record_revision' => self::revision($row)];
    }
}
