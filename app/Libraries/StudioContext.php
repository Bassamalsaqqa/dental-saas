<?php

declare(strict_types=1);

namespace App\Libraries;

/** Detect a stale Studio page. This is a comparison only, never a source of authority. */
final class StudioContext
{
    public static function marker(?object $owner = null): string
    {
        return self::digest($owner, true);
    }

    /** An exact patient creation retry may follow a return to the same membership. */
    public static function registrationReplayMarker(): string
    {
        return self::membershipReplayMarker();
    }

    /** Lookup continuity only. Write authorization remains bound to the current visit. */
    public static function membershipReplayMarker(): string
    {
        return self::digest(null, false);
    }

    private static function digest(?object $owner, bool $bindClinicVisit): string
    {
        $read = static fn (string $key) => $owner === null ? session($key) : $owner->get($key);
        $acting = $read('is_impersonating') === true;
        $global = $read('global_mode') === true;
        $parts = [
            (int) $read('user_id'),
            (int) $read('active_clinic_id'),
            (int) $read('active_clinic_membership_id'),
            (int) $acting,
            (int) $read('impersonated_clinic_id'),
            (int) $global,
        ];
        if ($global) {
            // Platform pages have no active clinic. Bind the destination shown on Exit.
            $returnClinic = $read('controlplane_return_clinic_id');
            $parts[] = is_int($returnClinic) || is_string($returnClinic) ? $returnClinic : '';
        }
        if ($acting) {
            $parts[] = $read('impersonation_visit')['id'] ?? '';
        } elseif ($bindClinicVisit && !$global && ($visit = $read('clinic_visit_id')) !== null) {
            $parts[] = $visit;
        }

        return hash('sha256', implode(':', $parts));
    }

    public static function stale(object $request): bool
    {
        return $request->hasHeader('X-Studio-Context')
            && $request->getHeaderLine('X-Studio-Context') !== self::marker();
    }

    /** Native forms must carry their own marker. AJAX may use the header alone.
     * When both are present, neither can override a stale or malformed counterpart.
     */
    public static function matchesSubmission(object $request): bool
    {
        if (self::stale($request)) {
            return false;
        }
        $field = $request->getPost('rendered_context');
        return $field === self::marker()
            || ($field === null && $request->isAJAX() && $request->hasHeader('X-Studio-Context'));
    }
}
