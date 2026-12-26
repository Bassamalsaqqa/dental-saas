<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\RecordRevision;

/** The day list already projects these fields. Detail and locked reads start from the original booking. */
final class AppointmentStageReview
{
    public static function effective(array $appointment, ?array $head): array
    {
        if ($head === null) {
            return $appointment;
        }
        $schedule = array_intersect_key($head, array_flip(AppointmentEffectiveSchedule::FIELDS));
        return array_replace($appointment, $schedule, ['schedule_revision' => $head['revision']]);
    }

    public static function revision(array $visit, ?string $stage = null): string
    {
        // A stage update writes only status and updated_at. Compare the actual booking
        // fields so a same-second edit is detected and a stage-only replay is identifiable.
        $fields = ['id', 'clinic_id', 'appointment_id', 'patient_id', 'appointment_type', 'notes',
            'created_by', 'created_at', 'deleted_at', ...AppointmentEffectiveSchedule::FIELDS];
        if (isset($visit['walk_in_arrived_at'])) $fields[] = 'walk_in_arrived_at';
        $review = [
            'status' => $stage ?? $visit['status'],
            'schedule_revision' => (string) ($visit['schedule_revision'] ?? 0),
        ];
        foreach ($fields as $field) {
            // UNION projections and single-row reads may return different numeric types.
            $review[$field] = isset($visit[$field]) ? (string) $visit[$field] : null;
        }
        return RecordRevision::of('appointment-stage', $review);
    }
}
