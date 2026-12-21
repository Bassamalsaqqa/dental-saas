<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Services\ClinicalActionRevision;

final class AppointmentEditReview
{
    private const SCHEDULE = ['appointment_date', 'appointment_time', 'duration', 'provider_user_id', 'room_id'];

    public static function revision(array $appointment): string
    {
        // The editor joins patient and creator labels. Compare only the stored appointment.
        return ClinicalActionRevision::forRecord('appointment-edit', $appointment);
    }

    public static function path(int $id, bool $amending): string
    {
        return "appointment/$id/edit" . ($amending ? '?correct_schedule=1' : '');
    }

    public static function draft(object $request, bool $amending): array
    {
        return FormRetry::fields($request, array_merge(self::SCHEDULE, $amending
            ? ['amendment_key', 'amendment_revision', 'amendment_reason']
            : ['appointment_type', 'notes']));
    }

    /** Check again on every render, including a language change, before rotating the retry URL. */
    public static function recover(array $retry, string $revision, bool $reschedulable, ?int $amendmentRevision): array
    {
        if ($amendmentRevision !== null) {
            $draft = $retry['draft'];
            if (preg_match('/^[a-f0-9]{32}$/D', (string) ($draft['amendment_key'] ?? ''))
                && (string) ($draft['amendment_revision'] ?? '') === (string) $amendmentRevision) {
                return $retry;
            }
            $retry['message'] = 'AppointmentEdit.correctionChanged';
        } elseif ($retry['message'] !== 'AppointmentEdit.reload' && RecordRevision::matches($retry['reviewed'] ?? null, $revision)) {
            if (!$reschedulable) {
                // A new encounter can lock scheduling without changing the appointment row.
                $retry['draft'] = array_intersect_key($retry['draft'], ['notes' => true]);
                $retry['errors'] = array_intersect_key($retry['errors'], ['notes' => true]);
            }
            return $retry;
        } else {
            $retry['message'] = 'AppointmentEdit.changed';
        }
        $retry['draft'] = [];
        $retry['errors'] = [];
        return $retry;
    }
}
