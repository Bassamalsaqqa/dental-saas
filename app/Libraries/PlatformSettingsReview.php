<?php

namespace App\Libraries;

/** Each form reads, reviews and writes only its own fields. */
final class PlatformSettingsReview
{
    public const CURRENCIES = ['ILS', 'USD', 'JOD', 'EUR', 'GBP'];

    public const CLINIC_RULES = [
        'default_timezone' => 'required|timezone',
        'default_date_format' => 'required|in_list[Y-m-d,m/d/Y,d/m/Y]',
        'default_time_format' => 'required|in_list[24,12]',
        'default_currency' => 'required|in_list[ILS,USD,JOD,EUR,GBP]',
        'default_currency_position' => 'required|in_list[before,after]',
        'default_appointment_duration' => 'required|integer|greater_than[0]|less_than[480]',
        'default_working_hours_start' => 'required|regex_match[/^([01]?[0-9]|2[0-3]):[0-5][0-9]$/]',
        'default_working_hours_end' => 'required|regex_match[/^([01]?[0-9]|2[0-3]):[0-5][0-9]$/]',
    ];

    public const WEEK = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    public const DEFAULTS = [
        'Profile' => [
            'platform_name' => 'DentaCare Cloud',
            'platform_support_email' => '',
            'platform_support_phone' => '',
            'platform_support_whatsapp_primary' => '',
            'platform_support_whatsapp_secondary' => '',
            'platform_support_website' => '',
        ],
        'Defaults' => [
            'default_timezone' => 'Asia/Jerusalem',
            'default_date_format' => 'd/m/Y',
            'default_time_format' => '12',
            'default_currency' => 'ILS',
            'default_currency_position' => 'after',
        ],
        'Hours' => [
            'default_appointment_duration' => 30,
            'default_working_hours_start' => '09:00',
            'default_working_hours_end' => '17:00',
            'default_working_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'],
        ],
        'Exports' => ['retention_mode' => 'latest', 'retention_last_n' => 5, 'retention_days' => 30],
        'Audits' => ['control_plane_audit_retention_days' => 365],
    ];

    public const EMAIL = ['name', 'slug', 'subject', 'body_html', 'body_text', 'status'];

    /** Compare normalized local clock values, including legacy single-digit hours. */
    public static function orderedHours(array &$values): bool
    {
        foreach (['default_working_hours_start', 'default_working_hours_end'] as $key) {
            $values[$key] = str_pad($values[$key], 5, '0', STR_PAD_LEFT);
        }
        return $values['default_working_hours_start'] < $values['default_working_hours_end'];
    }

    public static function revision(string $section, array $stored): string
    {
        $values = array_intersect_key($stored, self::DEFAULTS[$section]);
        foreach ($values as $key => $value) {
            // globalValues marks duplicate rows as null. Never turn ambiguity into approval.
            if ($key === 'default_working_days' ? !is_array($value) : !is_scalar($value)) {
                return '';
            }
        }
        // Keep missing rows distinct from explicitly saved defaults.
        return RecordRevision::of('platform-settings-' . $section, $values);
    }

    public static function email(array $row): string
    {
        return RecordRevision::of('platform-email-template', ['id'=>(int) $row['id']],
            array_intersect_key($row, array_flip([...self::EMAIL, 'updated_at'])));
    }

    /** Drop the entire rejected edit before even issuing a language-switch retry. */
    public static function review(array $result, array $revisions): array
    {
        $section = $result['section'];
        if (isset($result['draft']) && $section !== 'NewTemplate'
            && !RecordRevision::matches($result['revision'] ?? null, $revisions[$section] ?? '')) {
            unset($result['draft'], $result['fields'], $result['revision']);
            $result['problem'] = 'changed';
        }
        return $result;
    }
}
