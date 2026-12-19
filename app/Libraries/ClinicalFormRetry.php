<?php

namespace App\Libraries;

use CodeIgniter\Exceptions\PageNotFoundException;

/** Keep rejected forms in this operator's session. Never mix two tabs' posted fields. */
final class ClinicalFormRetry extends FormRetry
{
    /** Older forms without original ownership evidence may only keep the same patient. */
    public static function matchesPatient(array $record, array $input): bool
    {
        if (array_key_exists('original_patient_id', $input)) {
            return $input['original_patient_id'] === (string) $record['patient_id'];
        }
        $patient = $input['patient_id'] ?? null;
        return (is_string($patient) || is_int($patient)) && (string) $patient === (string) $record['patient_id'];
    }

    /** Check before validation so an already stale form cannot issue a draft under the new patient. */
    public static function checkPatient(array $record, array $input): void
    {
        if (!self::matchesPatient($record, $input)) {
            throw new PageNotFoundException();
        }
    }

    /** A locked control is omitted. An unassigned historical record posts an empty option. */
    public static function keepsDoctor(array $record, array $input): bool
    {
        if (!array_key_exists('treating_user_id', $input)) {
            return true;
        }
        $current = (int) ($record['treating_user_id'] ?? 0);
        $selected = $input['treating_user_id'];
        return ($current === 0 && $selected === '')
            || ((is_string($selected) || is_int($selected)) && (string) $selected === (string) $current);
    }

    /** A legacy selection without original evidence cannot authorize a correction. */
    public static function matchesDoctor(array $record, array $input): bool
    {
        if (array_key_exists('original_treating_user_id', $input)) {
            return $input['original_treating_user_id'] === (string) (int) ($record['treating_user_id'] ?? 0);
        }
        return self::keepsDoctor($record, $input);
    }

    /** Bind the draft to what the operator saw, never to a newer value read after submission. */
    public static function doctorRetry(array $record, array $input, array $retry): array
    {
        if (array_key_exists('original_treating_user_id', $input)) {
            $original = $input['original_treating_user_id'];
            $retry['original_treating_user_id'] = is_string($original) ? $original : null;
        }
        return self::reviewDoctor($record, $retry);
    }

    private static function reviewDoctor(array $record, array $retry): array
    {
        $evidence = array_key_exists('original_treating_user_id', $retry) ? $retry : $retry['draft'];
        if (!self::matchesDoctor($record, $evidence)) {
            unset($retry['draft']['treating_user_id']);
            $message = lang('DoctorScheduleSettings.changedDoctor');
            if (($retry['error'] ?? null) === $message) {
                unset($retry['error']);
            }
            $retry['errors']['treating_user_id'] = $message;
        }
        return $retry;
    }

    protected const SCOPE = 'clinical_retry';

    public static function takeEdit(object $session, string $path, mixed $token, array $doctorRecord): ?array
    {
        // Recheck before rotating the token so a language switch cannot revive a stale selection.
        return parent::take($session, $path, $token, review: static fn(array $data): array => self::reviewDoctor($doctorRecord, $data));
    }
}
