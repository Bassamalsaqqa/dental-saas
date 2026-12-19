<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\IonAuth;
use App\Models\ClinicUserModel;
use Closure;
use CodeIgniter\Session\SessionInterface;

/** First-party app selection only. Never resolve a worker or webhook actor here. */
final class WhatsAppStaffSession
{
    public function __construct(
        private readonly IonAuth $auth,
        private readonly SessionInterface $session,
        private readonly ClinicUserModel $memberships,
        private readonly PermissionService $permissions,
    ) {
    }

    /** Pass the explicitly confirmed clinic from the authenticated app action. */
    public function confirm(int $clinic): Closure
    {
        $binding = $this->current($clinic);
        return function () use ($clinic, $binding): ?array {
            if ($binding === null || $this->current($clinic) !== $binding) {
                return null;
            }
            return ['verified' => true, 'actor' => $binding['actor'], 'clinic' => $clinic];
        };
    }

    private function current(int $clinic): ?array
    {
        if ($clinic < 1 || !$this->auth->loggedIn()
            || $this->session->get('global_mode') !== false
            || !in_array($this->session->get('is_impersonating'), [null, false], true)
            || $this->session->get('impersonated_clinic_id') !== null
            || self::id($this->session->get('active_clinic_id')) !== $clinic) {
            return null;
        }
        $actor = self::id($this->auth->getUserId());
        $membership = self::id($this->session->get('active_clinic_membership_id'));
        $role = self::id($this->session->get('active_clinic_role_id'));
        if (!$actor || !$membership || !$role || $this->permissions->getTenantRoleId($actor, $clinic) !== $role) {
            return null;
        }
        $row = $this->memberships->getMembership($actor, $clinic);
        if (($row['status'] ?? null) !== 'active' || self::id($row['id'] ?? null) !== $membership
            || self::id($row['user_id'] ?? null) !== $actor || self::id($row['clinic_id'] ?? null) !== $clinic
            || self::id($row['role_id'] ?? null) !== $role) {
            return null;
        }
        return compact('actor', 'membership', 'role');
    }

    /** CI session values can originate from numeric database strings. */
    private static function id(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        $id = (int) $value;
        return $id > 0 && (string) $id === (string) $value ? $id : null;
    }
}
