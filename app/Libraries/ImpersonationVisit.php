<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Exceptions\PageNotFoundException;

/** Bind an exit to one visit. The controller still verifies platform authority. */
final class ImpersonationVisit
{
    public static function create(int $operator, int $clinic): array
    {
        return ['operator' => $operator, 'clinic' => $clinic, 'id' => bin2hex(random_bytes(16))];
    }

    public static function forForm(): string
    {
        $operator = (int) session('user_id');
        $clinic = (int) session('impersonated_clinic_id');
        $active = session('active_clinic_id');
        if (session('is_impersonating') !== true || session('global_mode') !== false
            || $operator <= 0 || $clinic <= 0 || ($active !== null && (int) $active !== $clinic)) {
            throw PageNotFoundException::forPageNotFound();
        }

        // Visits already open during an upgrade get a binding on their first authorized render.
        // Never issue or replace one in response to an exit submission.
        if (session('impersonation_visit') === null) {
            session()->set('impersonation_visit', self::create($operator, $clinic));
        }
        return self::currentId() ?? throw PageNotFoundException::forPageNotFound();
    }

    public static function matches(mixed $submitted): bool
    {
        $id = self::currentId();
        return $id !== null && is_string($submitted) && hash_equals($id, $submitted);
    }

    /** A native clinic session has no platform target. Authority is checked separately. */
    public static function allowsClinicWork(bool $platformAdmin): bool
    {
        if (session('global_mode') || (int) session('active_clinic_id') <= 0 || (int) session('user_id') <= 0) {
            return false;
        }
        if (!session('is_impersonating')) {
            return (int) session('impersonated_clinic_id') === 0;
        }
        return $platformAdmin && session('is_impersonating') === true && session('global_mode') === false
            && (int) session('impersonated_clinic_id') === (int) session('active_clinic_id')
            && self::currentId() !== null;
    }

    public static function permissionScope(): string
    {
        return hash('sha256', self::currentId() ?? 'none');
    }

    private static function currentId(): ?string
    {
        $visit = session('impersonation_visit');
        // Standing loss may clear active_clinic_id while the visit remains open.
        if (!is_array($visit) || ($visit['operator'] ?? null) !== (int) session('user_id')
            || ($visit['clinic'] ?? null) !== (int) session('impersonated_clinic_id')
            || !is_string($visit['id'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $visit['id'])) {
            return null;
        }
        return $visit['id'];
    }
}
