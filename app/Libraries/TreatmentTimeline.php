<?php

namespace App\Libraries;

use App\Services\ClinicSchedulingSettings;

/** Shared labels for stored treatment dates. A calendar day does not imply midnight. */
final class TreatmentTimeline
{
    public static function date($value): string
    {
        return ClinicSchedulingSettings::validDate($value) ? formatDate($value) : '—';
    }

    public static function completion(?string $value): string
    {
        if (preg_match('/^(.{10}) ([01]\d|2[0-3]):[0-5]\d:[0-5]\d$/D', (string) $value, $parts)
            && ClinicSchedulingSettings::validDate($parts[1])) {
            return formatDateTime($value);
        }
        return self::date($value);
    }

    public static function duration($days): string
    {
        return is_numeric($days) ? $days . ' ' . lang('Treatment.days') : '—';
    }

    public static function status(?string $value): string
    {
        return lang('Treatment.status_values')[$value ?? ''] ?? lang('Treatment.unknown');
    }
}
