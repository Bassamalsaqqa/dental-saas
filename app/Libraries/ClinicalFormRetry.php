<?php

namespace App\Libraries;

use CodeIgniter\Exceptions\PageNotFoundException;

/** Keep rejected forms in this operator's session. Never mix two tabs' posted fields. */
final class ClinicalFormRetry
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

    private static function prefix(object $session): string
    {
        $clinic = (int) $session->get('active_clinic_id');
        $actor = (int) $session->get('user_id');
        if ($clinic <= 0 || $actor <= 0 || $session->get('global_mode')) {
            throw new PageNotFoundException();
        }
        $mode = $session->get('is_impersonating') ? 'acting' : 'own';
        return "clinical_retry_{$clinic}_{$actor}_{$mode}_";
    }

    public static function issue(object $session, string $path, array $data): string
    {
        $prefix = self::prefix($session);
        $keys = array_filter($session->getTempKeys(), static fn($key) => str_starts_with($key, $prefix));
        foreach (array_slice($keys, 0, -15) as $key) {
            $session->removeTempdata($key);
        }
        $token = bin2hex(random_bytes(16));
        $session->setTempdata($prefix . $token, ['path'=>$path, 'until'=>time() + 180] + $data, 180);
        return $token;
    }

    public static function discard(object $session, string $path): void
    {
        $prefix = self::prefix($session);
        foreach ($session->getTempKeys() as $key) {
            if (str_starts_with($key, $prefix) && ($session->getTempdata($key)['path'] ?? null) === $path) {
                $session->removeTempdata($key);
            }
        }
    }

    public static function take(object $session, string $path, mixed $token, bool $languageSwitch = true, ?array $doctorRecord = null): ?array
    {
        if ($token === null) {
            return null;
        }
        if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/D', $token)) {
            throw new PageNotFoundException();
        }
        $prefix = self::prefix($session);
        $data = $session->getTempdata($prefix . $token);
        if (($data['path'] ?? null) !== $path || ($ttl = $data['until'] - time()) <= 0) {
            throw new PageNotFoundException();
        }
        $session->removeTempdata($prefix . $token);
        if ($doctorRecord !== null) {
            // Recheck before rotating the token so a language switch cannot revive a stale selection.
            $data = self::reviewDoctor($doctorRecord, $data);
        }
        if (!$languageSwitch) {
            return $data;
        }

        // The language switch needs a fresh single-use URL, with the original expiry.
        $next = bin2hex(random_bytes(16));
        $session->setTempdata($prefix . $next, $data, $ttl);
        return ['languageRetry'=>$next] + $data;
    }

    /** The shared form controls read old() and session errors. Supply only the current form. */
    public static function render(object $session, ?array $retry, callable $render)
    {
        $values = ['_ci_old_input'=>['post'=>$retry['draft'] ?? []], 'errors'=>$retry['errors'] ?? [], 'validation'=>null];
        if ($retry !== null) {
            $values['error'] = $retry['error'] ?? null;
        }
        $previous = [];
        foreach ($values as $key=>$value) {
            $old = $session->get($key);
            if ($old === $value || ($old === null && !$retry)) {
                continue;
            }
            $previous[$key] = $old;
            $session->set($key, $value);
        }
        try {
            return $render();
        } finally {
            foreach ($previous as $key=>$value) {
                if ($value === null) {
                    $session->remove($key);
                } else {
                    $session->set($key, $value);
                }
            }
        }
    }
}
