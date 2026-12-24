<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\RecordRevision;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;

/** A cancelled or missed visit stays closed. Only scheduling fields seed its replacement. */
final class AppointmentRebooking
{
    public static function eligible(?array $source, int $clinicId): bool
    {
        return $clinicId > 0 && (int) ($source['clinic_id'] ?? 0) === $clinicId
            && (int) ($source['id'] ?? 0) > 0 && (int) ($source['patient_id'] ?? 0) > 0
            && ($source['deleted_at'] ?? null) === null
            && in_array($source['status'] ?? null, AppointmentRecoveryQueueService::STATUSES, true);
    }

    public static function matches(?array $source, int $clinicId, array $input): bool
    {
        return self::eligible($source, $clinicId)
            && ClinicSchedulingSettings::positiveInt($input['rebook_from'] ?? null) === (int) $source['id']
            && ClinicSchedulingSettings::positiveInt($input['patient_id'] ?? null) === (int) $source['patient_id']
            && empty($input['clinical_procedure_id'])
            && RecordRevision::matches($input['rebook_revision'] ?? null, AppointmentStageReview::revision($source));
    }

    /** Only the committed create event links these visits. Another upcoming
     * appointment for the same patient can be unrelated to the missed visit.
     */
    public static function replacement(BaseConnection $db, int $clinicId, array $source): ?array
    {
        if (!self::eligible($source, $clinicId)) {
            return null;
        }
        $appointments = $db->escapeIdentifiers($db->prefixTable('appointments'));
        $events = $db->escapeIdentifiers($db->prefixTable('activity_logs'));
        $row = $db->query(
            "SELECT a.id, a.appointment_date, a.appointment_time, a.status
             FROM {$appointments} a
             JOIN {$events} e ON e.clinic_id = a.clinic_id AND e.entity_id = a.id
             WHERE a.clinic_id = ? AND a.patient_id = ? AND a.deleted_at IS NULL
               AND e.entity_type = 'appointment' AND e.action = 'create'
               AND JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(e.metadata), e.metadata, NULL), '$.rebooked_from')) = ?
             ORDER BY e.id DESC LIMIT 1",
            [$clinicId, (int) $source['patient_id'], (string) $source['id']]
        )->getRowArray();
        if (!$row) {
            return null;
        }
        $schedule = new AppointmentEffectiveSchedule($db);
        return AppointmentStageReview::effective($row, $schedule->ready()
            ? $schedule->head($clinicId, (int) $row['id']) : null);
    }

    public static function draft(array $source, DateTimeImmutable $now): array
    {
        $draft = array_intersect_key($source, array_flip([
            'patient_id', 'appointment_type', 'duration', 'provider_user_id', 'room_id',
        ]));
        $draft['rebook_from'] = (int) $source['id'];
        $draft['rebook_revision'] = AppointmentStageReview::revision($source);
        $draft['appointment_date'] = $now->format('Y-m-d');
        if ($source['status'] === 'cancelled' && ClinicTemporalPolicyService::isUpcoming(
            (string) ($source['appointment_date'] ?? ''), (string) ($source['appointment_time'] ?? ''),
            (int) ($source['duration'] ?? 0), $now->getTimezone(), $now
        )) {
            $draft['appointment_date'] = $source['appointment_date'];
            $draft['appointment_time'] = $source['appointment_time'];
        }
        return $draft;
    }
}
