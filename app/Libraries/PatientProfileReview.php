<?php

namespace App\Libraries;

/** The drawer and full editor replace the same fields. Medical alerts have their own review. */
final class PatientProfileReview
{
    public const FIELDS = [
        'first_name', 'last_name', 'phone', 'email', 'date_of_birth', 'gender', 'city', 'notes',
    ];

    public static function revision(array $patient): string
    {
        $fields = ['clinic_id', 'id', 'patient_id', ...self::FIELDS];
        return RecordRevision::of('patient-profile', array_intersect_key($patient, array_flip($fields)));
    }

    /** Review again on every retry, including a language switch, before rotating the token. */
    public static function recover(array $retry, string $revision, string $alertRevision): array
    {
        if (!RecordRevision::matches($retry['reviewed'] ?? null, $revision)) {
            $retry['draft'] = [];
            $retry['errors'] = [];
            $retry['message'] = 'PatientProfile.changed';
        } elseif (isset($retry['reviewedAlerts']) && !RecordRevision::matches($retry['reviewedAlerts'], $alertRevision)) {
            $retry['draft'] = array_intersect_key($retry['draft'], array_flip(self::FIELDS));
            $retry['message'] = 'UI.patientAlertsChanged';
        }
        return $retry;
    }
}
