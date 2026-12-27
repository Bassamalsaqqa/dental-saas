<?php

namespace App\Libraries;

/** Only the values shown together in one editable form belong to its revision. */
final class ClinicSettingsReview
{
    public const PROFILE = [
        'clinic_name' => '', 'clinic_address' => '', 'clinic_phone' => '',
        'clinic_email' => '', 'clinic_website' => '', 'clinic_tagline' => '',
        'clinic_logo_path' => '',
    ];
    public const SYSTEM = [
        'timezone' => 'Asia/Jerusalem', 'date_format' => 'd/m/Y',
        'time_format' => '12', 'ui_language' => 'en',
    ];
    public const HOURS = [
        'working_hours_start' => '09:00', 'working_hours_end' => '17:00',
        'appointment_duration' => '30',
        'working_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'],
    ];

    public static function revision(string $section, int $clinic, array $settings): string
    {
        $fields = match ($section) {
            'clinic' => self::PROFILE,
            'system' => self::SYSTEM,
            'hours' => self::HOURS,
        };
        foreach ($fields as $key => $default) {
            $value = $settings[$key] ?? $default;
            $fields[$key] = is_scalar($value) ? (string) $value : $value;
        }
        return RecordRevision::of('clinic-settings-' . $section, ['clinic' => $clinic], $fields);
    }

    /** A rejected edit may only be restored beside the values originally reviewed. */
    public static function canRestore(array $retry, string $revision, int $clinic, array $rooms): bool
    {
        if (!isset($retry['room_action'])) {
            return RecordRevision::matches($retry['revision'] ?? null, $revision);
        }
        if ($retry['room_action'] === 'create') {
            return true;
        }
        foreach ($rooms as $room) {
            if ((int) $room['id'] === ($retry['room_id'] ?? null)) {
                return RecordRevision::matches($retry['revision'] ?? null, self::room($clinic, $room));
            }
        }
        return false;
    }

    public static function roomPreference(int $clinic, int $doctor, array $preferences, array $rooms): string
    {
        return RecordRevision::of('doctor-room-preference', [
            'clinic'=>$clinic, 'doctor'=>$doctor, 'room'=>$preferences[$doctor] ?? null,
        ], array_column($rooms, 'name', 'id'));
    }

    public static function room(int $clinic, array $row): string
    {
        return RecordRevision::of('clinic-room', [
            'clinic' => $clinic, 'id' => (int) $row['id'],
            'name' => $row['name'], 'active' => (int) $row['is_active'],
        ]);
    }
}
