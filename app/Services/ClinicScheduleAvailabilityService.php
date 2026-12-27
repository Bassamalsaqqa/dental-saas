<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Shared pure availability helper and interval validator used by canonical booking
 * and pre-pilot schedule impact evaluation.
 */
final class ClinicScheduleAvailabilityService
{
    /**
     * A historical visit of unknown assignment consumes one place, never every resource.
     * Count simultaneous visits only, including when two short visits meet inside a longer one.
     */
    public static function conflicts(array $visits, string $date, string $time, int $duration,
        DateTimeZone $zone, int $doctor, int $room, int $capacity): bool
    {
        return self::conflictsForChoices($visits, $date, $time, $duration, $zone, [$doctor=>true], [$room=>true], $capacity);
    }

    /** Candidate maps are keyed by eligible ID. The same pair must be free throughout. */
    public static function conflictsForChoices(array $visits, string $date, string $time, int $duration,
        DateTimeZone $zone, array $doctors, array $rooms, int $capacity): bool
    {
        return self::availableChoices($visits, $date, $time, $duration, $zone, $doctors, $rooms, $capacity) === null;
    }

    /** Return only IDs from the authorized directory, never reservation details. */
    public static function availableChoices(array $visits, string $date, string $time, int $duration,
        DateTimeZone $zone, array $doctors, array $rooms, int $capacity): ?array
    {
        if (!$doctors || !$rooms || $capacity < 1 || self::validateAppointmentInterval($date, $time, $duration, $zone)) return null;
        $start = (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
        $changes = [];
        foreach ($visits as $visit) {
            $raw = $visit['appointment_time'] ?? '';
            $length = ClinicSchedulingSettings::positiveInt($visit['duration'] ?? null, 480);
            if (!$length || !is_string($raw) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::00)?$/D', $raw)) return null;
            $from = (int) substr($raw, 0, 2) * 60 + (int) substr($raw, 3, 2);
            $until = $from + $length;
            if ($until >= 1440) return null;
            if ($from >= $start + $duration || $until <= $start) continue;
            if (self::validateAppointmentInterval($date, substr($raw, 0, 5), $length, $zone)) return null;
            unset($doctors[(int) $visit['provider_user_id']], $rooms[(int) $visit['room_id']]);
            if (!$doctors || !$rooms) return null;
            $changes[$from] = ($changes[$from] ?? 0) + 1;
            $changes[$until] = ($changes[$until] ?? 0) - 1;
        }
        ksort($changes, SORT_NUMERIC);
        $occupied = 0;
        foreach ($changes as $delta) {
            $occupied += $delta;
            if ($occupied >= $capacity) return null;
        }
        return ['available_provider_ids'=>array_keys($doctors), 'available_room_ids'=>array_keys($rooms)];
    }

    public static function resolveClinicOnlyWindows(string $date, array $clinicHours, ?array $profile, bool $eligible): array
    {
        if (!$eligible) return [null, 'PROVIDER_NOT_ELIGIBLE'];
        $days = $clinicHours['days'] ?? null;
        if (!ClinicSchedulingSettings::validDate($date)
            || !ClinicSchedulingSettings::validTime($clinicHours['start'] ?? null)
            || !ClinicSchedulingSettings::validTime($clinicHours['end'] ?? null)
            || $clinicHours['start'] >= $clinicHours['end'] || !is_array($days) || count(array_filter($days, 'is_string')) !== count($days)
            || array_diff($days, ['monday','tuesday','wednesday','thursday','friday','saturday','sunday'])) {
            return [null, 'INVALID_CLINIC_HOURS'];
        }
        if (!in_array(strtolower((new DateTimeImmutable($date))->format('l')), $days, true)) {
            return [[], 'OUTSIDE_CLINIC_HOURS'];
        }
        return [[['start' => $clinicHours['start'], 'end' => $clinicHours['end']]], null];
    }

    /**
     * Pure validation of appointment date, time, duration, midnight crossing, and DST intervals.
     * Rejects gaps (spring forward non-existent time) and folds (fall back ambiguous time).
     *
     * @return array{compliant: bool, code: string, reason: string}|null Null if valid, error array if invalid.
     */
    public static function validateAppointmentInterval(
        string $date,
        string $time,
        int $duration,
        DateTimeZone $tz
    ): ?array {
        if (!ClinicSchedulingSettings::validDate($date)) {
            return ['compliant' => false, 'code' => 'INVALID_DATE', 'reason' => 'Invalid date format (YYYY-MM-DD required)'];
        }

        if (!ClinicSchedulingSettings::validTime($time)) {
            return ['compliant' => false, 'code' => 'INVALID_TIME', 'reason' => 'Invalid time format (HH:MM required)'];
        }

        if ($duration < 1 || $duration > 480) {
            return ['compliant' => false, 'code' => 'INVALID_DURATION', 'reason' => 'Duration must be between 1 and 480 minutes'];
        }

        $startMinutes = ((int) substr($time, 0, 2) * 60) + (int) substr($time, 3, 2);
        $endMinutes = $startMinutes + $duration;

        if ($endMinutes >= 1440) {
            return ['compliant' => false, 'code' => 'CROSS_MIDNIGHT', 'reason' => 'Appointments cannot cross midnight'];
        }

        $endTimeStr = sprintf('%02d:%02d', intdiv($endMinutes, 60), $endMinutes % 60);

        // Gap test: check whether start and end local timestamps exist in local time
        $dtStart = DateTimeImmutable::createFromFormat('!Y-m-d H:i', "{$date} {$time}", $tz);
        if (!$dtStart || $dtStart->format('Y-m-d H:i') !== "{$date} {$time}") {
            return [
                'compliant' => false,
                'code' => 'INVALID_DST_INTERVAL',
                'reason' => 'The selected appointment time does not exist in local time (daylight saving time gap)',
            ];
        }

        $dtEnd = DateTimeImmutable::createFromFormat('!Y-m-d H:i', "{$date} {$endTimeStr}", $tz);
        if (!$dtEnd || $dtEnd->format('Y-m-d H:i') !== "{$date} {$endTimeStr}") {
            return [
                'compliant' => false,
                'code' => 'INVALID_DST_INTERVAL',
                'reason' => 'The appointment interval falls into a local daylight saving time gap',
            ];
        }

        // Transition scan: inspect transitions crossing this local day
        $dayStartUtc = strtotime("{$date} 00:00:00 UTC") - 86400;
        $dayEndUtc = strtotime("{$date} 23:59:59 UTC") + 86400;
        $transitions = $tz->getTransitions($dayStartUtc, $dayEndUtc);

        if (is_array($transitions) && count($transitions) > 1) {
            $apptStartNaiveSec = strtotime("{$date} {$time}:00 UTC");
            $apptEndNaiveSec = strtotime("{$date} {$endTimeStr}:00 UTC");

            for ($i = 1; $i < count($transitions); $i++) {
                $tr = $transitions[$i];
                $prev = $transitions[$i - 1];
                $offsetDelta = $tr['offset'] - $prev['offset'];

                if ($offsetDelta === 0) {
                    continue;
                }

                $transTs = $tr['ts'];
                $localBefore = $transTs + $prev['offset'];
                $localAfter = $transTs + $tr['offset'];

                if ($offsetDelta > 0) {
                    // Gap (Spring forward): [localBefore, localAfter) does not exist
                    if ($apptStartNaiveSec < $localAfter && $apptEndNaiveSec > $localBefore) {
                        return [
                            'compliant' => false,
                            'code' => 'INVALID_DST_INTERVAL',
                            'reason' => 'The selected appointment time crosses a local daylight saving time gap',
                        ];
                    }
                } else {
                    // Fold (Fall back): [localAfter, localBefore] occurs twice (ambiguous)
                    if ($apptStartNaiveSec < $localBefore && $apptEndNaiveSec > $localAfter) {
                        return [
                            'compliant' => false,
                            'code' => 'AMBIGUOUS_DST_INTERVAL',
                            'reason' => 'The selected appointment time is ambiguous due to daylight saving time transition',
                        ];
                    }
                }
            }
        }

        return null;
    }
}
