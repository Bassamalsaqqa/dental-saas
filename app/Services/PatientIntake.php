<?php

declare(strict_types=1);

namespace App\Services;

/** Short registration is available only when the database can represent missing details. */
final class PatientIntake
{
    public static function available(): bool
    {
        return self::supports(db_connect()->getFieldData('patients'));
    }

    public static function supports(array $columns): bool
    {
        $nullable = array_column($columns, 'nullable', 'name');
        return ($nullable['phone'] ?? false) === true && ($nullable['gender'] ?? false) === true
            && ($nullable['date_of_birth'] ?? false) === true;
    }

    /** Keep posted values subject to the usual validation. Never invent a number or demographic. */
    public static function optionalFields(array $input, ?array $existing = null): array
    {
        if ($existing !== null) {
            // Only fields already missing may stay missing when the profile is edited.
            return array_values(array_filter(['phone','date_of_birth','gender'], static fn($field) =>
                array_key_exists($field, $existing) && $existing[$field] === null && ($input[$field] ?? '') === ''));
        }
        $optional = [];
        foreach (['date_of_birth','gender'] as $field) {
            if (($input[$field] ?? '') === '') {
                $optional[] = $field;
            }
        }
        if (($input['no_phone'] ?? null) === '1' && ($input['phone'] ?? '') === '') {
            $optional[] = 'phone';
        }
        return $optional;
    }
}
