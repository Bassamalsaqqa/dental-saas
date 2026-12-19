<?php

namespace App\Libraries;

/** A booking can outlive a redirect or a language change. It never reserves a slot. */
final class BookingDraft
{
    public static function key(mixed $token, int $actor): ?string
    {
        $clinic = (int) session('active_clinic_id');
        if ($clinic <= 0 || $actor <= 0 || $actor !== (int) session('user_id')
            || session('global_mode') || session('is_impersonating') || session('impersonated_clinic_id')
            || !is_string($token) || !preg_match('/^[a-f0-9]{48}$/D', $token)
            || !has_permission('appointments', 'create')) {
            return null;
        }
        return "appointment_doctor_{$clinic}_{$actor}_{$token}";
    }

    public static function issue(array $fields, int $actor): ?string
    {
        $token = bin2hex(random_bytes(24));
        $key = self::key($token, $actor);
        if (!$key) {
            return null;
        }
        $prefix = substr($key, 0, -strlen($token));
        $session = session();
        $keys = array_values(array_filter($session->getTempKeys(), static fn($k) => str_starts_with($k, $prefix)));
        foreach (array_slice($keys, 0, -15) as $old) {
            $session->removeTempdata($old);
        }
        $session->setTempdata($key, $fields, 900);
        return $token;
    }
}
