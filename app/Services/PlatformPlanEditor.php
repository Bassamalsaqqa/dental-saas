<?php

namespace App\Services;

use stdClass;

/** Only the fields displayed by the platform editor are editable. A missing limit stays absent. */
final class PlatformPlanEditor
{
    public const TERMS = ['monthly', 'yearly', 'lifetime'];

    /** Form name => storage key, label, initial value for a new plan only. */
    public const LIMITS = [
        'user_seats'=>['users_max', 'planSeats', -1],
        'patient_limit'=>['patients_active_max', 'planPatients', -1],
        'storage_gb'=>['storage_gb', 'planStorage', -1],
        'attachments_max_file_mb'=>['attachments_max_file_mb', 'planAttachmentSize', 5],
        'trial_days'=>['trial_days', 'planTrial', 0],
        'export_quota'=>['exports', 'planExports', -1],
        'email_quota'=>['notifications_email', 'planEmail', -1],
    ];

    /** Explicit flags only. A reports grant can also give access to finance reports. */
    public const FEATURES = [
        'appointments'=>['appointments', true],
        'finance'=>['finance', true],
        'inventory'=>['inventory', true],
        'reports'=>['reports', true],
        'finance_reports'=>['finance_reports.enabled', true],
        'exports'=>['exports.enabled', false],
        'attachments'=>['attachments.enabled', false],
        'contracts'=>['contracts.enabled', false],
        'signature'=>['contracts.signature.enabled', false],
        'kiosk'=>['kiosk.enabled', false],
        'email'=>['notifications.email.enabled', true],
        'whatsapp'=>['notifications.whatsapp.enabled', false],
        'email_templates'=>['email_templates', true],
        'audit_exports'=>['audit_exports', false],
        'chairside_notes'=>['chairside_notes', false],
        'claims_hub'=>['claims_hub', false],
    ];

    /** Directory and onboarding must describe the same stored plan, including missing limits. */
    public static function summary(array $plan): array
    {
        $limits = json_decode($plan['limits_json'] ?? '', true);
        $price = $limits['price'] ?? null;
        $term = $limits['duration'] ?? null;
        $summary = [
            'price'=>is_numeric($price) ? '$' . number_format((float) $price, 2) : lang('Studio.planNotSet'),
            'term'=>in_array($term, self::TERMS, true) ? lang('Studio.' . $term) : '',
        ];
        foreach (['patient_limit','user_seats','storage_gb'] as $field) {
            [$key, $label] = self::LIMITS[$field];
            $value = $limits[$key] ?? null;
            $summary['limits'][$label] = match (true) {
                !is_numeric($value) => lang('Studio.planNotSet'),
                $key === 'users_max' && (float) $value < 0 && !in_array($value, [-1,'-1'], true) => lang('Studio.planSeatLegacy'),
                (float) $value === -1.0, $key === 'storage_gb' && (float) $value === 0.0 => lang('Studio.unlimited'),
                default => (string) $value,
            };
        }
        return $summary;
    }

    public static function revision(array $plan): string
    {
        return hash('sha256', serialize([
            (int) $plan['id'], $plan['name'], $plan['status'], $plan['limits_json'], $plan['features_json'],
        ]));
    }

    private static function document(?array $plan, string $key): stdClass
    {
        if (!$plan) return new stdClass();
        $value = json_decode((string) ($plan[$key] ?? ''));
        if ($value === []) return new stdClass();
        if (!($value instanceof stdClass)) throw new \UnexpectedValueException('Unreadable plan');
        return $value;
    }

    /** Read object-shaped storage and array-shaped form fields with the same allowlist. */
    private static function read(mixed $data, string $path): mixed
    {
        foreach (explode('.', $path) as $key) {
            $data = is_array($data) ? ($data[$key] ?? null) : ($data->{$key} ?? null);
        }
        return $data;
    }

    private static function setFlag(stdClass $root, string $path, bool $value): bool
    {
        $keys = explode('.', $path);
        $last = array_pop($keys);
        foreach ($keys as $key) {
            if (!property_exists($root, $key) || $root->$key === []) $root->$key = new stdClass();
            if (!($root->$key instanceof stdClass)) return false;
            $root = $root->$key;
        }
        if (isset($root->$last) && !is_scalar($root->$last)) return false;
        $root->$last = $value;
        return true;
    }

    private static function checked(string $key, mixed $stored): bool
    {
        // A string or integer is not an explicit grant for reporting or exporting.
        if (in_array($key, ['reports', 'finance_reports', 'exports', 'whatsapp'], true)) return $stored === true;
        return in_array($stored, [true, 1, '1'], true);
    }

    public static function form(?array $plan, array $draft = []): array
    {
        $limits = self::document($plan, 'limits_json');
        $features = self::document($plan, 'features_json');
        $values = [
            'name'=>$plan['name'] ?? '',
            'status'=>$plan['status'] ?? 'active',
            'price'=>$plan ? ($limits->price ?? '') : 0,
            'duration'=>$plan ? ($limits->duration ?? '') : 'monthly',
            'description'=>$limits->description ?? '',
        ];
        foreach (self::LIMITS as $field=>[$key, , $initial]) {
            $values[$field] = $plan ? ($limits->$key ?? '') : $initial;
        }
        foreach ($values as $field=>$value) {
            if (is_float($value)) $values[$field] = json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
            if (!is_scalar($value)) throw new \UnexpectedValueException('Unreadable plan field');
            if (is_string($draft[$field] ?? null)) $values[$field] = $draft[$field];
        }
        $flags = [];
        foreach (self::FEATURES as $key=>[$path, $initial]) {
            $posted = self::read($draft['features'] ?? [], $path);
            $flags[$key] = [
                'name'=>'features[' . str_replace('.', '][', $path) . ']',
                'checked'=>$posted !== null ? $posted === '1' : ($plan ? self::checked($key, self::read($features, $path)) : $initial),
            ];
        }
        $whatsappLimit = PlanGuard::whatsAppLimit($limits->notifications_whatsapp ?? null);
        return compact('values', 'flags', 'whatsappLimit');
    }

    public static function submission(array $post, ?array $plan): array
    {
        $text = static fn(string $key) => is_string($post[$key] ?? null) ? trim($post[$key]) : null;
        $name = $text('name');
        $status = $text('status');
        $errors = [];
        if ($name === null || $name === '' || mb_strlen($name) > 100) $errors['plan-name'] = lang('Studio.planNameCheck');
        if (!in_array($status, ['active','inactive'], true)) $errors['plan-status'] = lang('Studio.checkFields');

        $limits = self::document($plan, 'limits_json');
        $features = self::document($plan, 'features_json');
        $limitsChanged = $featuresChanged = !$plan;
        if (!$plan) self::setFlag($features, 'notifications.sms.enabled', false);

        $fields = ['price'=>['price','planPrice'], 'duration'=>['duration','planDuration'],
            'description'=>['description','planDescription']] + self::LIMITS;
        foreach ($fields as $field=>[$key, $label]) {
            $value = $text($field);
            $previous = $limits->$key ?? null;
            if ($plan && is_scalar($previous)) {
                $priorText = is_float($previous) ? json_encode($previous, JSON_PRESERVE_ZERO_FRACTION) : (string) $previous;
                if ($field === 'description') {
                    $priorText = str_replace(["\r\n", "\r"], "\n", $priorText);
                    if ($value !== null) $value = str_replace(["\r\n", "\r"], "\n", $value);
                }
                if (trim($priorText) === $value) continue;
            }
            if ($plan && $previous === null && $value === '') continue;
            if ($value === null || ($previous !== null && !is_scalar($previous))) {
                $value = null;
            } elseif ($key === 'duration') {
                if (!in_array($value, self::TERMS, true)) $value = null;
            } elseif ($key !== 'description') {
                $value = SettingsService::normalizeToLatinDigits(str_replace(['٫','−'], ['.','-'], $value));
                if ($key === 'price') {
                    $value = preg_match('/^\d+(?:\.\d{1,2})?$/D', $value) && is_finite((float) $value) ? (float) $value : null;
                } else {
                    $value = filter_var($value, FILTER_VALIDATE_INT, [
                        'options'=>['min_range'=>$key === 'trial_days' ? 0 : -1], 'flags'=>FILTER_NULL_ON_FAILURE,
                    ]);
                }
            }
            if ($value === null) {
                $errors['plan-' . $field] = lang('Studio.' . $label) . ' · ' . lang('Studio.planCheckValue');
            } elseif ($value !== $previous) {
                $limits->$key = $value;
                $limitsChanged = true;
            }
        }

        foreach (self::FEATURES as $key=>[$path]) {
            $value = self::read($post['features'] ?? [], $path);
            $enabled = $value === '1';
            if (!in_array($value, ['0','1'], true)) {
                $errors['plan-' . $key] = lang('Studio.planIncomplete');
            } elseif (!$plan || $enabled !== self::checked($key, self::read($features, $path))) {
                if (!self::setFlag($features, $path, $enabled)) $errors['plan-' . $key] = lang('Studio.planIncomplete');
                $featuresChanged = true;
            }
        }

        if ($errors) return ['errors'=>$errors, 'changes'=>[]];
        // Do not re-encode either map on a rename. In particular, do not manufacture grants.
        $changes = compact('name', 'status');
        if ($limitsChanged) $changes['limits_json'] = json_encode($limits, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        if ($featuresChanged) $changes['features_json'] = json_encode($features, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        return compact('changes', 'errors');
    }
}
