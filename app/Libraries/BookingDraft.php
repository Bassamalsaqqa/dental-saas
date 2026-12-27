<?php

namespace App\Libraries;

/** A booking can outlive a redirect or a language change. It never reserves a slot. */
final class BookingDraft
{
    public static function canResume(int $actor): bool
    {
        if (ApiRuntimeContext::getUserId() !== null || ApiRuntimeContext::getClinicId() !== null) return false;
        $clinic = (int)session('active_clinic_id');
        if ($clinic <= 0 || $actor <= 0 || $actor !== (int)session('user_id') || session('global_mode')) return false;
        if (session('is_impersonating') || session('impersonated_clinic_id')) {
            if ((int)session('impersonated_clinic_id') !== $clinic || session('is_impersonating') !== true
                || !(new \App\Services\PermissionService())->allowsClinicWork($actor, $clinic)) return false;
        }
        return has_permission('appointments', 'create');
    }

    public static function key(mixed $token, int $actor): ?string
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{48}$/D', $token) || !self::canResume($actor)) {
            return null;
        }
        return 'appointment_doctor_' . StudioContext::marker() . '_' . $token;
    }

    /** Validate a previously issued link without extending its expiry. */
    public static function pendingKey(mixed $token, int $actor, ?string $step = null): ?string
    {
        $key = self::key($token, $actor);
        $saved = $key ? (session()->getTempdata($key)['step'] ?? null) : null;
        return in_array($saved, ['doctor', 'return'], true) && ($step === null || $step === $saved) ? $key : null;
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
