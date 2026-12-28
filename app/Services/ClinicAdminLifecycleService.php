<?php

namespace App\Services;

use App\Libraries\RecordRevision;
use App\Models\ClinicModel;
use App\Models\ClinicSubscriptionModel;
use App\Models\ClinicUserModel;
use App\Models\RoleModel;
use App\Models\SettingsModel;
use App\Models\UserModel;
use App\Services\ControlPlaneAuditService;
use App\Services\PermissionService;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

class ClinicAdminLifecycleService
{
    public const STATE_HEALTHY = 'healthy';
    public const STATE_DISABLED_USER = 'disabled_user';
    public const STATE_INACTIVE_MEMBERSHIP = 'inactive_membership';
    public const STATE_MISSING_AUTHORITY = 'missing_authority';
    public const STATE_UNASSIGNED = 'unassigned';

    public const SETTING_KEY_DESIGNATED_ADMIN = 'designated_admin_user_id';

    protected ClinicModel $clinicModel;
    protected ClinicUserModel $clinicUserModel;
    protected UserModel $userModel;
    protected RoleModel $roleModel;
    protected SettingsModel $settingsModel;
    protected ControlPlaneAuditService $auditService;
    protected PermissionService $permissionService;
    protected array $roleCache = [];

    public function __construct()
    {
        $this->clinicModel = new ClinicModel();
        $this->clinicUserModel = (new ClinicUserModel())->withoutTenantScope();
        $this->userModel = new UserModel();
        $this->roleModel = new RoleModel();
        $this->settingsModel = (new SettingsModel())->withoutTenantScope();
        $this->auditService = new ControlPlaneAuditService();
        $this->permissionService = new PermissionService();
    }

    /**
     * Map machine result codes to localized UI messages.
     * Preserves stable machine codes and supports variable substitution (Delta Finding 3).
     */
    public function formatLocalizedMessage(array $result, array $params = []): string
    {
        $code = (string) ($result['code'] ?? '');
        if ($code !== '') {
            $key = 'UI.clinicAdminCode_' . $code;
            $localized = lang($key, $params);
            if ($localized !== $key && $localized !== '') {
                if ($code === 'commit_uncertain' && isset($result['clinic_id'])) {
                    $id = (int) $result['clinic_id'];
                    return lang('Studio.platformClinic') . " \u{2066}#$id\u{2069} · " . $localized;
                }
                return $localized;
            }
        }

        return (string) ($result['message'] ?? '');
    }

    private const ADMIN_SLUGS = ['practice_manager', 'clinic_admin'];
    private const STAFF_SLUGS = ['read_only', 'receptionist'];

    private function lockRoleCandidates(BaseConnection $db, array $slugs): array
    {
        $rows = $db->query('SELECT id, slug, is_active, is_doctor FROM roles
            WHERE clinic_id IS NULL AND slug IN (?, ?) ORDER BY id FOR UPDATE', $slugs);
        if (!$rows) {
            throw new \RuntimeException('Role lock failed');
        }
        return $rows->getResultArray();
    }

    // Use the same preference as the read-only resolvers. A disabled primary
    // must not silently change the selected role to a different fallback.
    private function selectLockedRole(array $roles, array $slugs): array
    {
        foreach ($slugs as $slug) {
            $matches = array_values(array_filter($roles, static fn(array $role) => $role['slug'] === $slug));
            if ($matches) {
                if (count($matches) !== 1 || (int) $matches[0]['is_active'] !== 1) {
                    throw new \RuntimeException('Selected role unavailable');
                }
                return $matches[0];
            }
        }
        throw new \RuntimeException('Required role missing');
    }

    /**
     * Resolve the primary admin role strictly by slug (prefer practice_manager, fallback clinic_admin).
     * Fails closed if absent without using magic numeric IDs.
     */
    public function resolveAdminRole(): array
    {
        $role = $this->roleModel->getBySlug(self::ADMIN_SLUGS[0]);
        if (!$role) {
            $role = $this->roleModel->getBySlug(self::ADMIN_SLUGS[1]);
        }
        if (!$role) {
            throw new \RuntimeException('No clinic administrator role found in the system.');
        }

        return $role;
    }

    /**
     * Check if a given role ID has administrative / management capabilities for a clinic.
     * Supports preloaded roles map and memoization to eliminate N+1 queries (Delta Finding 5).
     */
    public function isManagerRole(int $roleId, ?array $preloadedRolesMap = null, ?int $clinicId = null): bool
    {
        if ($roleId <= 0) {
            return false;
        }

        if ($preloadedRolesMap !== null) {
            $role = $preloadedRolesMap[$roleId] ?? null;
        } else {
            if (!isset($this->roleCache[$roleId])) {
                $this->roleCache[$roleId] = $this->roleModel->find($roleId);
            }
            $role = $this->roleCache[$roleId];
        }

        // Match PermissionService::getTenantRoleId without querying once per membership.
        return (int) ($role['is_active'] ?? 0) === 1
            && array_key_exists('clinic_id', $role)
            && ($role['clinic_id'] === null || ($clinicId > 0 && (int) $role['clinic_id'] === $clinicId))
            && in_array($role['slug'] ?? '', self::ADMIN_SLUGS, true);
    }

    /**
     * Resolve standard staff role for demotion strictly by slug (prefer read_only, fallback receptionist).
     * Fails closed if absent without using magic numeric IDs.
     */
    public function resolveStaffRole(): array
    {
        $role = $this->roleModel->getBySlug(self::STAFF_SLUGS[0]);
        if (!$role) {
            $role = $this->roleModel->getBySlug(self::STAFF_SLUGS[1]);
        }
        if (!$role) {
            throw new \RuntimeException('No staff role found for demotion.');
        }

        return $role;
    }

    /**
     * Resolve administrator information for multiple clinics in bulk.
     * Guarantees identical resolution logic to getClinicAdministrator without per-row N+1 queries.
     *
     * @param int[] $clinicIds
     * @return array<int, array>
     */
    public function getClinicAdministrators(array $clinicIds): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $clinicIds), static fn($id) => $id > 0)));
        if (empty($cleanIds)) {
            return [];
        }

        // 1. Fetch explicit designations in bulk from settings
        $settingsRows = $this->settingsModel
            ->whereIn('clinic_id', $cleanIds)
            ->where('setting_key', self::SETTING_KEY_DESIGNATED_ADMIN)
            ->findAll();

        $settings = array_column($settingsRows, null, 'clinic_id');
        $designatedMap = [];
        foreach ($settingsRows as $s) {
            $val = (int) ($s['setting_value'] ?? 0);
            if ($val > 0) {
                $designatedMap[(int) $s['clinic_id']] = $val;
            }
        }

        // 2. Separate clinics with explicit designation from those needing legacy fallback
        $clinicsWithDesignation = [];
        $clinicsNeedingFallback = [];
        foreach ($cleanIds as $cid) {
            if (isset($designatedMap[$cid])) {
                $clinicsWithDesignation[$cid] = $designatedMap[$cid];
            } else {
                $clinicsNeedingFallback[] = $cid;
            }
        }

        // 3. For designated clinics, fetch the candidate membership for (clinic_id, user_id)
        $membershipsByClinic = [];
        $designatedMemberships = [];
        if (!empty($clinicsWithDesignation)) {
            $designatedMemberships = $this->clinicUserModel
                ->whereIn('clinic_id', array_keys($clinicsWithDesignation))
                ->whereIn('user_id', array_values($clinicsWithDesignation))
                ->findAll();
            foreach ($designatedMemberships as $dm) {
                $cid = (int) $dm['clinic_id'];
                $uid = (int) $dm['user_id'];
                if (($clinicsWithDesignation[$cid] ?? 0) === $uid) {
                    $membershipsByClinic[$cid] = $dm;
                }
            }
        }

        // 4. For fallback clinics, fetch memberships ordered by created_at ASC with deterministic id ASC tie-breaker (Delta Finding 5)
        $fallbackMembershipsByClinic = [];
        $rawFallback = [];
        if (!empty($clinicsNeedingFallback)) {
            $rawFallback = $this->clinicUserModel
                ->select('clinic_users.*, users.active as user_active')
                ->join('users', 'users.id = clinic_users.user_id')
                ->whereIn('clinic_users.clinic_id', $clinicsNeedingFallback)
                ->orderBy('clinic_users.created_at', 'ASC')
                ->orderBy('clinic_users.id', 'ASC')
                ->findAll();
        }

        // Preload ALL role IDs required across both designated and fallback memberships in ONE batch query (Delta Finding 5)
        $preloadedRoleIds = [];
        foreach ($designatedMemberships as $dm) {
            if (!empty($dm['role_id'])) {
                $preloadedRoleIds[] = (int) $dm['role_id'];
            }
        }
        foreach ($rawFallback as $rf) {
            if (!empty($rf['role_id'])) {
                $preloadedRoleIds[] = (int) $rf['role_id'];
            }
        }
        $preloadedRoleIds = array_values(array_unique(array_filter($preloadedRoleIds)));

        $rolesMap = [];
        if (!empty($preloadedRoleIds)) {
            $roleRows = $this->roleModel->whereIn('id', $preloadedRoleIds)->findAll();
            foreach ($roleRows as $r) {
                $rId = (int) $r['id'];
                $rolesMap[$rId] = $r;
                $this->roleCache[$rId] = $r;
            }
        }

        if (!empty($rawFallback)) {
            $groupedFallback = [];
            foreach ($rawFallback as $rf) {
                $groupedFallback[(int) $rf['clinic_id']][] = $rf;
            }

            foreach ($clinicsNeedingFallback as $cid) {
                $members = $groupedFallback[$cid] ?? [];
                $chosen = null;
                // Priority 1: Active user, Active membership, Manager role (evaluated in memory via $rolesMap)
                foreach ($members as $m) {
                    if ((int) $m['user_active'] === 1 && ($m['status'] ?? '') === 'active' && $this->isManagerRole((int) $m['role_id'], $rolesMap, $cid)) {
                        $chosen = $m;
                        break;
                    }
                }
                // Priority 2: Any Manager role (evaluated in memory via $rolesMap)
                if (!$chosen) {
                    foreach ($members as $m) {
                        if ($this->isManagerRole((int) $m['role_id'], $rolesMap, $cid)) {
                            $chosen = $m;
                            break;
                        }
                    }
                }
                if ($chosen) {
                    $fallbackMembershipsByClinic[$cid] = $chosen;
                }
            }
        }

        // 5. Gather all user IDs that need loading (roles already preloaded in $rolesMap)
        $userIdsToLoad = [];
        foreach ($cleanIds as $cid) {
            if (isset($clinicsWithDesignation[$cid])) {
                $userIdsToLoad[] = $clinicsWithDesignation[$cid];
            } elseif (isset($fallbackMembershipsByClinic[$cid])) {
                $userIdsToLoad[] = (int) $fallbackMembershipsByClinic[$cid]['user_id'];
            }
        }

        $usersMap = [];
        if (!empty($userIdsToLoad)) {
            $userRows = $this->userModel->whereIn('id', array_values(array_unique($userIdsToLoad)))->findAll();
            foreach ($userRows as $u) {
                $usersMap[(int) $u['id']] = $u;
            }
        }

        // 6. Assemble the payload for each clinic
        $results = [];
        foreach ($cleanIds as $cid) {
            $designatedUserId = $clinicsWithDesignation[$cid] ?? 0;
            $candidateMembership = null;
            $designationSource = 'none';

            if ($designatedUserId > 0) {
                $candidateMembership = $membershipsByClinic[$cid] ?? null;
                $designationSource = 'designated';
            } elseif (isset($fallbackMembershipsByClinic[$cid])) {
                $candidateMembership = $fallbackMembershipsByClinic[$cid];
                $designationSource = 'fallback';
                $designatedUserId = (int) $candidateMembership['user_id'];
            }

            $isDesignated = ($designationSource === 'designated');
            $isFallback = ($designationSource === 'fallback');

            if (!$candidateMembership && $designatedUserId <= 0) {
                $results[$cid] = [
                    'has_admin' => false,
                    'has_explicit_admin' => false,
                    'is_designated' => false,
                    'is_fallback' => false,
                    'status' => self::STATE_UNASSIGNED,
                    'state' => self::STATE_UNASSIGNED,
                    'state_label' => 'Unassigned',
                    'source_label' => 'Unassigned',
                    'is_healthy' => false,
                    'account_active' => false,
                    'membership_active' => false,
                    'has_admin_authority' => false,
                    'designation_source' => 'none',
                    'assigned_since' => null,
                    'issues' => ['No administrator is currently assigned to this clinic.'],
                    'issue_codes' => ['clinicAdminIssueNoAdmin'],
                    'admin_user' => null,
                    'user' => null,
                    'membership' => null,
                    'role' => null,
                    'admin_name' => 'None',
                    'admin_email' => 'None',
                    'action_required' => 'assign',
                ];
                continue;
            }

            $userId = $candidateMembership ? (int) $candidateMembership['user_id'] : $designatedUserId;
            $user = $usersMap[$userId] ?? null;

            if (!$user) {
                $results[$cid] = [
                    'has_admin' => false,
                    'has_explicit_admin' => $isDesignated,
                    'is_designated' => $isDesignated,
                    'is_fallback' => $isFallback,
                    'status' => self::STATE_UNASSIGNED,
                    'state' => self::STATE_UNASSIGNED,
                    'state_label' => 'User Missing',
                    'source_label' => $isDesignated ? 'Explicitly Designated' : 'Legacy Candidate',
                    'is_healthy' => false,
                    'account_active' => false,
                    'membership_active' => false,
                    'has_admin_authority' => false,
                    'designation_source' => $designationSource,
                    'assigned_since' => null,
                    'issues' => ['The designated user record no longer exists in the database.'],
                    'issue_codes' => ['clinicAdminIssueUserMissing'],
                    'admin_user' => null,
                    'user' => null,
                    'membership' => $candidateMembership,
                    'role' => null,
                    'admin_name' => 'Unknown',
                    'admin_email' => 'Unknown',
                    'account_missing' => true,
                    'action_required' => 'review_account',
                ];
                continue;
            }

            $roleId = $candidateMembership ? (int) ($candidateMembership['role_id'] ?? 0) : 0;
            $role = $rolesMap[$roleId] ?? null;
            $isManager = $this->isManagerRole($roleId, $rolesMap, $cid);

            $userActive = (int) ($user['active'] ?? 0) === 1;
            $membershipActive = $candidateMembership && ($candidateMembership['status'] ?? '') === 'active';

            $issues = [];
            $issueCodes = [];
            if (!$userActive) {
                $issues[] = 'User account is deactivated in the system.';
                $issueCodes[] = 'clinicAdminIssueDeactivated';
            }
            if (!$candidateMembership) {
                $issues[] = 'Designated administrator membership in this clinic is missing or revoked.';
                $issueCodes[] = 'clinicAdminIssueMembershipMissing';
            } elseif (!$membershipActive) {
                $issues[] = 'User membership in this clinic is inactive or revoked.';
                $issueCodes[] = 'clinicAdminIssueMembershipInactive';
            }
            if (!$isManager) {
                $issues[] = 'User does not possess the Practice Manager role in this clinic.';
                $issueCodes[] = 'clinicAdminIssueNotManager';
            }

            // Determine State
            if (!$userActive) {
                $state = self::STATE_DISABLED_USER;
                $stateLabel = 'Account Disabled Globally';
                $actionRequired = 'restore_or_replace';
            } elseif (!$membershipActive) {
                $state = self::STATE_INACTIVE_MEMBERSHIP;
                $stateLabel = 'Membership Inactive';
                $actionRequired = 'restore_or_replace';
            } elseif (!$isManager) {
                $state = self::STATE_MISSING_AUTHORITY;
                $stateLabel = 'Missing Admin Authority';
                $actionRequired = 'grant_authority_or_replace';
            } else {
                $state = self::STATE_HEALTHY;
                $stateLabel = 'Healthy';
                $actionRequired = null;
            }

            $fullName = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
            if ($fullName === '') {
                $fullName = $user['username'] ?? $user['email'];
            }

            $userData = [
                'id' => (int) $user['id'],
                'email' => $user['email'] ?? '',
                'username' => $user['username'] ?? '',
                'first_name' => $user['first_name'] ?? '',
                'last_name' => $user['last_name'] ?? '',
                'phone' => $user['phone'] ?? '',
                'name' => $fullName,
                'active' => (int) ($user['active'] ?? 0),
                'is_active' => $userActive,
            ];

            $results[$cid] = [
                'has_admin' => true,
                'has_explicit_admin' => $isDesignated,
                'is_designated' => $isDesignated,
                'is_fallback' => $isFallback,
                'status' => $state,
                'state' => $state,
                'state_label' => $stateLabel,
                'source_label' => $isDesignated ? 'Explicitly Designated' : 'Legacy Candidate',
                'is_healthy' => $state === self::STATE_HEALTHY,
                'account_active' => $userActive,
                'membership_active' => $membershipActive,
                'has_admin_authority' => $isManager,
                'roster_only' => $user['email'] === null,
                'designation_source' => $designationSource,
                'assigned_since' => $candidateMembership['created_at'] ?? null,
                'issues' => $issues,
                'issue_codes' => $issueCodes,
                'admin_user' => $userData,
                'user' => $userData,
                'membership' => $candidateMembership ? [
                    'id' => (int) $candidateMembership['id'],
                    'clinic_id' => (int) $candidateMembership['clinic_id'],
                    'user_id' => (int) $candidateMembership['user_id'],
                    'role_id' => (int) $candidateMembership['role_id'],
                    'status' => $candidateMembership['status'] ?? 'inactive',
                    'is_active' => $membershipActive,
                    'created_at' => $candidateMembership['created_at'] ?? null,
                    'updated_at' => $candidateMembership['updated_at'] ?? null,
                ] : null,
                'role' => $role ? [
                    'id' => (int) $role['id'],
                    'name' => $role['name'] ?? '',
                    'slug' => $role['slug'] ?? '',
                    'is_manager' => $isManager,
                ] : null,
                'admin_name' => $fullName,
                'admin_email' => $user['email'] ?? '',
                'action_required' => $actionRequired,
            ];
        }

        foreach ($cleanIds as $cid) {
            $results[$cid]['setting_revision'] = ClinicAdministratorReview::setting($settings[$cid] ?? null);
        }
        return $results;
    }

    /**
     * Get the complete administrator status and state for a clinic.
     * Explicit designation is authoritative and NEVER silently replaced with legacy fallback (Finding 1).
     */
    public function getClinicAdministrator(int $clinicId): array
    {
        $clinic = $this->clinicModel->find($clinicId);
        if (!$clinic) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException("Clinic not found: {$clinicId}");
        }

        $all = $this->getClinicAdministrators([$clinicId]);
        return $all[$clinicId] + ['clinic_status' => $clinic['status']];
    }

    /**
     * Get designated admin user ID from settings table.
     */
    public function getDesignatedAdminUserId(int $clinicId): int
    {
        $setting = $this->settingsModel
            ->where('clinic_id', $clinicId)
            ->where('setting_key', self::SETTING_KEY_DESIGNATED_ADMIN)
            ->first();

        return $setting ? (int) ($setting['setting_value'] ?? 0) : 0;
    }

    /**
     * Store designated admin user ID in settings table.
     */
    private function setDesignatedAdminUserId(int $clinicId, int $userId): void
    {
        $existing = $this->settingsModel
            ->where('clinic_id', $clinicId)
            ->where('setting_key', self::SETTING_KEY_DESIGNATED_ADMIN)
            ->first();

        $data = [
            'clinic_id' => $clinicId,
            'setting_key' => self::SETTING_KEY_DESIGNATED_ADMIN,
            'setting_value' => (string) $userId,
            'setting_type' => 'number',
            'description' => 'Designated primary clinic administrator user ID',
        ];

        if ($existing) {
            if ((string) ($existing['setting_value'] ?? '') === (string) $userId) {
                return;
            }
            $updated = $this->settingsModel->update($existing['id'], $data);
            if ($updated === false) {
                $errors = $this->settingsModel->errors();
                throw new \RuntimeException('Failed to update designated admin setting: ' . json_encode($errors));
            }
        } else {
            $inserted = $this->settingsModel->insert($data);
            if ($inserted === false) {
                $errors = $this->settingsModel->errors();
                throw new \RuntimeException('Failed to insert designated admin setting: ' . json_encode($errors));
            }
        }
    }

    /**
     * Fallback lookup: find effective primary admin membership for a clinic.
     * Strictly requires a valid manager role (Finding 7).
     * Non-manager memberships are never inferred as administrators.
     */
    private function findEffectivePrimaryMembership(int $clinicId): ?array
    {
        $allMemberships = $this->clinicUserModel
            ->select('clinic_users.*, users.active as user_active')
            ->join('users', 'users.id = clinic_users.user_id')
            ->where('clinic_users.clinic_id', $clinicId)
            ->orderBy('clinic_users.created_at', 'ASC')
            ->orderBy('clinic_users.id', 'ASC')
            ->findAll();

        if (empty($allMemberships)) {
            return null;
        }

        // Priority 1: Active user, Active membership, Manager role
        foreach ($allMemberships as $m) {
            if ((int) $m['user_active'] === 1 && $m['status'] === 'active' && $this->isManagerRole((int) $m['role_id'], clinicId: $clinicId)) {
                return $m;
            }
        }

        // Priority 2: Any Manager role
        foreach ($allMemberships as $m) {
            if ($this->isManagerRole((int) $m['role_id'], clinicId: $clinicId)) {
                return $m;
            }
        }

        // Without a manager role, administrator state is unassigned
        return null;
    }

    /** Candidates are the actual displayed memberships keyed by clinic and user, including absent repairs. */
    public function administratorReviews(array $admins, array $candidates, array $accounts): array
    {
        if (!$candidates) return [];
        $db = $this->clinicUserModel->db;
        $members = array_column($admins, 'membership');
        foreach ($candidates as $choices) {
            foreach ($choices as $member) $members[] = $member;
        }
        $roles = ClinicAdministratorReview::roles($db, $members, [...self::ADMIN_SLUGS, ...self::STAFF_SLUGS], false);
        return ClinicAdministratorReview::revisions($db, $admins, $candidates, $accounts, $roles, self::ADMIN_SLUGS, self::STAFF_SLUGS);
    }

    /** Single-candidate read for callers without a roster page. Never refresh a submitted review. */
    public function reviewAdministrator(int $clinic, int $user): string
    {
        $member = $this->clinicUserModel->where(['clinic_id' => $clinic, 'user_id' => $user])->first();
        $account = $this->userModel->select('id, active, email, username, first_name, last_name')->find($user);
        return $this->administratorReviews([$clinic => $this->getClinicAdministrator($clinic)],
            [$clinic => [$user => $member]], [$user => $account])[$clinic][$user];
    }

    private function reviewed(BaseConnection $db, array $roles, array $accounts, array $admin, int $clinic, int $user,
        ?array $member, string $revision): bool
    {
        $current = ClinicAdministratorReview::revisions($db, [$clinic => $admin], [$clinic => [$user => $member]],
            $accounts, $roles, self::ADMIN_SLUGS, self::STAFF_SLUGS);
        return RecordRevision::matches($revision, $current[$clinic][$user]);
    }

    private function canStartMutation(BaseConnection $db): bool
    {
        foreach ([$this->clinicModel, $this->clinicUserModel, $this->settingsModel, $this->roleModel,
            $this->userModel, $this->auditService->getAuditModel()] as $model) {
            if ($model->db !== $db) {
                return false;
            }
        }
        return $db->transDepth === 0 && $db->transStatus();
    }

    private function lockDesignation(BaseConnection $db, int $clinicId, ?string &$status = null): ?array
    {
        // Lock the whole clinic row before any consistent read. getClinicAdministrator
        // reads its status again under this lock, alongside the review's audit history.
        $clinic = $db->query('SELECT id, status FROM clinics WHERE id = ? FOR UPDATE', [$clinicId]);
        if (!$clinic || !$clinic->getRowArray()) {
            throw new \RuntimeException('Clinic lock unavailable.');
        }
        $status = $clinic->getRow('status');
        $settings = $db->query(
            'SELECT * FROM settings WHERE clinic_id = ? AND setting_key = ? FOR UPDATE',
            [$clinicId, self::SETTING_KEY_DESIGNATED_ADMIN]
        );
        if (!$settings) {
            throw new \RuntimeException('Designation lock unavailable.');
        }
        $rows = $settings->getResultArray();
        if (count($rows) > 1) throw new \RuntimeException('Ambiguous administrator designation.');
        return $rows[0] ?? null;
    }

    private function lockAccounts(BaseConnection $db, int $actor, int $target, ?int $previous = null): array
    {
        $rows = $db->query(
            'SELECT id, active, email, username, first_name, last_name FROM users WHERE id IN ? ORDER BY id FOR UPDATE',
            [array_values(array_filter([$actor, $target, $previous]))]
        );
        if (!$rows) {
            throw new \RuntimeException('Account lock failed');
        }
        return array_column($rows->getResultArray(), null, 'id');
    }

    private const ASSIGNMENT_FROM = ' FROM user_roles ur STRAIGHT_JOIN roles r ON r.id = ur.role_id
                  WHERE ur.user_id IN (?, ?)';

    // An ordinary read can establish a snapshot before a concurrent change and
    // cause MariaDB 11.8 to reject a later locking read (1020). Lock candidates
    // before roster reads, but preserve the order of business denials.
    private function lockEligibility(BaseConnection $db, int $actor, int $target, ?array $member, ?array $previous = null): array
    {
        $admin = $this->lockRoleCandidates($db, self::ADMIN_SLUGS);
        $staff = $previous ? $this->lockRoleCandidates($db, self::STAFF_SLUGS) : [];
        $roles = ClinicAdministratorReview::roles($db, [$member, $previous],
            array_column([...$admin, ...$staff], 'id'), true);
        if (!$db->query('SELECT ur.id' . self::ASSIGNMENT_FROM . ' FOR UPDATE', [$actor, $target])) {
            throw new \RuntimeException('Assignment lock failed');
        }
        return [$admin, $staff, $roles];
    }

    private function authorityDenial(BaseConnection $db, array $accounts, int $actor, int $target): ?array
    {
        // NOW() is fixed at statement start. Lock even inactive/expired assignments
        // and their roles first, then evaluate both grants in a fresh current read.
        $rows = $db->query("SELECT ur.user_id" . self::ASSIGNMENT_FROM . "
            AND ur.is_active = 1 AND r.slug = 'super_admin'
            AND r.clinic_id IS NULL AND r.is_active = 1
            AND (ur.expires_at IS NULL OR ur.expires_at > NOW()) FOR UPDATE", [$actor, $target]);
        if (!$rows) {
            throw new \RuntimeException('Platform authority check failed');
        }
        $grants = array_column($rows->getResultArray(), null, 'user_id');
        if ((int) ($accounts[$actor]['active'] ?? 0) !== 1 || !isset($grants[$actor])) {
            return ['success' => false, 'code' => 'operator_forbidden'];
        }
        if (isset($grants[$target])) {
            return ['success' => false, 'code' => 'superadmin_forbidden'];
        }
        return null;
    }

    private function beginMutation(BaseConnection $db, bool &$owned): void
    {
        if (!$this->canStartMutation($db) || !$db->transBegin()) {
            throw new \RuntimeException('Administrator change requires its own transaction.');
        }
        $owned = true;
        if ($db->transDepth !== 1) {
            throw new \RuntimeException('Administrator transaction unavailable.');
        }
    }

    private function commitMutation(BaseConnection $db, bool $audited, bool &$committing): void
    {
        if (!$audited || !$db->transStatus() || $db->transDepth !== 1) {
            throw new \RuntimeException('Administrator transaction failed.');
        }
        // A lost acknowledgement may follow a durable commit. Never replay this write.
        $committing = true;
        if (!$db->transCommit() || $db->transDepth !== 0 || !$db->transStatus()) {
            throw new \RuntimeException('Administrator commit unconfirmed.');
        }
    }

    private function rollbackMutation(BaseConnection $db): void
    {
        try {
            if ($db->transRollback() && $db->transDepth === 0) {
                return;
            }
        } catch (\Throwable) {
            // Retire the socket below without masking the original outcome.
        }
        log_message('error', 'CLINIC_ADMIN_ROLLBACK_FAILED');
        try {
            $db->close();
            if ($db->transDepth > 0) {
                // CI close retains depth. Reconnect abandons the lost transaction.
                $db->reconnect();
            }
        } catch (\Throwable) {
            log_message('error', 'CLINIC_ADMIN_CONNECTION_RETIREMENT_FAILED');
        }
    }

    /**
     * Assign a user as designated clinic administrator for an unassigned clinic.
     * Assign is for unassigned clinics ONLY; it must not double as replace (Finding 3).
     * Rejects cross-clinic candidates and inactive memberships (Finding 2).
     * Enforces row-level concurrency lock on clinic and membership rows (Fix 1 & 3).
     */
    public function assignAdministrator(
        int $clinicId,
        int $userId,
        int $actorUserId,
        ?string $reason = null,
        bool $fromUserProfile = false,
        string $revision = ''
    ): array {
        if ($actorUserId <= 0) {
            throw new \InvalidArgumentException('A valid authenticated actor user ID is required.');
        }

        $db = Database::connect();
        if (!$this->canStartMutation($db)) {
            return ['success' => false, 'code' => 'system_error'];
        }
        $clinic = $this->clinicModel->find($clinicId);
        if (!$clinic) {
            return ['success' => false, 'code' => 'clinic_not_found', 'message' => 'Clinic not found.'];
        }

        $owned = $committing = false;
        try {
            $this->beginMutation($db, $owned);
            $settingRow = $this->lockDesignation($db, $clinicId);
            $accounts = $this->lockAccounts($db, $actorUserId, $userId);
            $targetUser = $accounts[$userId] ?? null;
            if (!$targetUser) {
                return ['success' => false, 'code' => 'user_not_found', 'message' => 'Selected user not found.'];
            }

            if ((int) ($targetUser['active'] ?? 0) !== 1) {
                return ['success' => false, 'code' => 'user_inactive', 'message' => 'Cannot assign a deactivated user. Activate the user account first.'];
            }

            // Lock and re-read target membership row inside transaction (Fix 3)
            $targetMembership = $db->query(
                'SELECT * FROM clinic_users WHERE clinic_id = ? AND user_id = ? FOR UPDATE',
                [$clinicId, $userId]
            )->getRowArray();

            [$adminCandidates, , $roles] = $this->lockEligibility($db, $actorUserId, $userId, $targetMembership);

            // Check if an explicit primary administrator is already assigned to this clinic
            $designatedAdminId = (int) ($settingRow['setting_value'] ?? 0);
            if ($designatedAdminId > 0) {
                return [
                    'success' => false,
                    'code' => 'already_assigned',
                    'message' => 'An administrator is already assigned to this clinic. Use the Replace Administrator action to change administrators.',
                ];
            }

            // If no explicit designation exists, check for an unpersisted legacy fallback candidate
            $currentAdmin = $this->getClinicAdministrator($clinicId);
            if ($currentAdmin['has_admin'] && !empty($currentAdmin['admin_user']['id'])) {
                $fallbackUserId = (int) $currentAdmin['admin_user']['id'];
                if ($userId !== $fallbackUserId) {
                    // A different user is being assigned while an unconfirmed legacy fallback exists.
                    // Must use Replace Administrator to specify previous manager handling.
                    return [
                        'success' => false,
                        'code' => 'fallback_conflict',
                        'message' => 'A legacy manager currently acts as fallback administrator for this clinic. Use Replace Administrator to specify previous manager handling.',
                    ];
                }
                // When $userId === $fallbackUserId, this explicitly confirms the fallback candidate as primary administrator!
            }

            if (!$targetMembership) {
                return [
                    'success' => false,
                    'code' => 'cross_clinic_forbidden',
                    'message' => 'The selected user is not a member of this clinic. Cross-clinic administrator assignment is forbidden.',
                ];
            }

            // Revalidate active status on locked row inside transaction (Fix 3)
            if (($targetMembership['status'] ?? '') !== 'active') {
                return [
                    'success' => false,
                    'code' => 'inactive_membership_forbidden',
                    'message' => 'The selected user has an inactive or revoked membership in this clinic. Inactive memberships cannot be assigned as administrator.',
                ];
            }

            $adminRole = $this->selectLockedRole($adminCandidates, self::ADMIN_SLUGS);
            if (!$this->reviewed($db, $roles, $accounts, $currentAdmin, $clinicId, $userId, $targetMembership, $revision)) {
                return ['success' => false, 'code' => 'stale_state'];
            }
            if ($denial = $this->authorityDenial($db, $accounts, $actorUserId, $userId)) {
                return $denial;
            }

            if ((int)$targetMembership['role_id'] !== (int)$adminRole['id'] && (new ClinicDutyImpact($db))->blocks($clinicId, $userId, $adminRole)) {
                return ['success'=>false, 'code'=>'assigned_visits'];
            }
            // Promote target user membership to administrator role (do not alter membership status)
            $updated = $this->clinicUserModel->update($targetMembership['id'], [
                'role_id' => $adminRole['id'],
            ]);
            if ($updated === false) {
                $errors = $this->clinicUserModel->errors();
                throw new \RuntimeException('Failed to update clinic user membership role: ' . json_encode($errors));
            }

            // Record designated admin in clinic settings
            $this->setDesignatedAdminUserId($clinicId, $userId);

            // Audit with explicit actor and transactional fail-closed enforcement (Finding 3)
            $audited = $this->auditService->logEvent('clinic_admin_assigned', [
                'actor_user_id' => $actorUserId,
                'route' => $fromUserProfile
                    ? "/controlplane/users/{$userId}/admin/designate"
                    : "/controlplane/clinics/{$clinicId}/admin/assign",
                'method' => 'POST',
                'metadata' => [
                    'additional_role_ids' => [],
                    'previous_additional_role_ids' => $targetMembership ? MembershipReview::clearLinks($db, (int)$targetMembership['id']) : [],
                    'clinic_id' => $clinicId,
                    'actor_user_id' => $actorUserId,
                    'target_user_id' => $userId,
                    'target_email' => $targetUser['email'] ?? '',
                    'previous_user_id' => null,
                    'role_id' => $adminRole['id'],
                    'reason' => $reason ?? 'Assigned by control-plane operator',
                ],
            ], failClosed: true);

            $this->commitMutation($db, $audited, $committing);

            return [
                'success' => true,
                'code' => 'admin_assigned',
                'message' => "Administrator successfully assigned to {$clinic['name']}.",
            ];
        } catch (\Throwable) {
            log_message('error', $committing ? 'CLINIC_ADMIN_ASSIGN_COMMIT_UNCERTAIN' : 'CLINIC_ADMIN_ASSIGN_FAILED');
            return $committing
                ? ['success' => false, 'code' => 'commit_uncertain', 'clinic_id' => $clinicId]
                : ['success' => false, 'code' => 'system_error'];
        } finally {
            if ($owned && $db->transDepth > 0) {
                $this->rollbackMutation($db);
            }
        }
    }

    /**
     * Replace an existing clinic administrator.
     * Enforces clinic membership boundary and active status (Finding 2).
     * Enforces row-level concurrency lock and stale-state checks (Finding 3 & 4).
     */
    public function replaceAdministrator(
        int $clinicId,
        int $newUserId,
        int $actorUserId,
        string|bool $previousAdminAction = '',
        ?string $reason = null,
        ?int $expectedCurrentAdminUserId = null,
        bool $fromUserProfile = false,
        string $revision = ''
    ): array {
        if ($actorUserId <= 0) {
            throw new \InvalidArgumentException('A valid authenticated actor user ID is required.');
        }

        $db = Database::connect();
        if (!$this->canStartMutation($db)) {
            return ['success' => false, 'code' => 'system_error'];
        }
        $clinic = $this->clinicModel->find($clinicId);
        if (!$clinic) {
            return ['success' => false, 'code' => 'clinic_not_found', 'message' => 'Clinic not found.'];
        }

        // Concurrency protection: expectedCurrentAdminUserId is strictly required (Round 2 Finding 2)
        if ($expectedCurrentAdminUserId === null || (int) $expectedCurrentAdminUserId <= 0) {
            return [
                'success' => false,
                'code' => 'missing_expected_admin',
                'message' => 'Expected current administrator ID is required for concurrency protection.',
            ];
        }

        // Strict validation of previousAdminAction: no silent defaulting (Round 2 Finding 2)
        if (!in_array($previousAdminAction, ['demote_to_staff', 'keep_role', 'deactivate_membership'], true)) {
            return [
                'success' => false,
                'code' => 'invalid_previous_admin_action',
                'message' => 'A valid action for the previous administrator must be specified.',
            ];
        }


        $owned = $committing = false;
        try {
            $this->beginMutation($db, $owned);
            $this->lockDesignation($db, $clinicId);
            $accounts = $this->lockAccounts($db, $actorUserId, $newUserId, $expectedCurrentAdminUserId);
            $newUser = $accounts[$newUserId] ?? null;
            if (!$newUser) {
                return ['success' => false, 'code' => 'user_not_found', 'message' => 'Replacement user not found.'];
            }

            if ((int) ($newUser['active'] ?? 0) !== 1) {
                return ['success' => false, 'code' => 'user_inactive', 'message' => 'Replacement user account is deactivated.'];
            }

            // Lock and re-read replacement user membership row inside transaction (Fix 3)
            $targetMembership = $db->query(
                'SELECT * FROM clinic_users WHERE clinic_id = ? AND user_id = ? FOR UPDATE',
                [$clinicId, $newUserId]
            )->getRowArray();

            if (!$targetMembership) {
                return [
                    'success' => false,
                    'code' => 'cross_clinic_forbidden',
                    'message' => 'The selected replacement user is not a member of this clinic. Cross-clinic administrator assignment is forbidden.',
                ];
            }

            // Revalidate active status on locked row inside transaction (Fix 3)
            if (($targetMembership['status'] ?? '') !== 'active') {
                return [
                    'success' => false,
                    'code' => 'inactive_membership_forbidden',
                    'message' => 'The selected replacement user has an inactive or revoked membership in this clinic. Inactive memberships cannot be appointed as administrator.',
                ];
            }

            // Only the expected predecessor can pass the stale-state check below.
            $prevMembership = $db->query(
                'SELECT * FROM clinic_users WHERE clinic_id = ? AND user_id = ? FOR UPDATE',
                [$clinicId, $expectedCurrentAdminUserId]
            )->getRowArray();

            [$adminCandidates, $staffCandidates, $roles] = $this->lockEligibility(
                $db, $actorUserId, $newUserId, $targetMembership, $prevMembership
            );

            $currentAdmin = $this->getClinicAdministrator($clinicId);
            $previousUserId = $currentAdmin['has_admin'] && $currentAdmin['user'] ? (int) $currentAdmin['user']['id'] : null;

            // Concurrency / Stale Replacement Check (Finding 4)
            if ($expectedCurrentAdminUserId !== null) {
                $expectedId = (int) $expectedCurrentAdminUserId;
                $actualId = $previousUserId !== null ? (int) $previousUserId : 0;
                if ($expectedId !== $actualId) {
                    return [
                        'success' => false,
                        'code' => 'stale_state',
                        'message' => 'The clinic administrator has been modified by another operator. Please refresh the page and try again.',
                    ];
                }
            }

            if ($previousUserId === $newUserId) {
                return ['success' => false, 'code' => 'already_admin', 'message' => 'The selected user is already the administrator of this clinic.'];
            }

            $adminRole = $this->selectLockedRole($adminCandidates, self::ADMIN_SLUGS);
            if ($prevMembership && $previousAdminAction === 'demote_to_staff') {
                $staffRole = $this->selectLockedRole($staffCandidates, self::STAFF_SLUGS);
            }
            if (!$prevMembership && $previousAdminAction !== 'keep_role') {
                return ['success' => false, 'code' => 'previous_membership_missing'];
            }

            $currentAdmin['membership'] = $prevMembership;
            if (!$this->reviewed($db, $roles, $accounts, $currentAdmin, $clinicId, $newUserId, $targetMembership, $revision)) {
                return ['success' => false, 'code' => 'stale_state'];
            }
            if ($denial = $this->authorityDenial($db, $accounts, $actorUserId, $newUserId)) {
                return $denial;
            }
            // As in ClinicMembershipService, a roster-only doctor must retain a doctor role.
            if ($previousAdminAction === 'demote_to_staff' && !isset($accounts[$previousUserId]['email'])) {
                return ['success' => false, 'code' => 'roster_only_demotion'];
            }

            $changes = [];
            $outcome = $prevMembership ? 'unchanged' : 'absent';
            if ($previousAdminAction === 'deactivate_membership') {
                if ($prevMembership['status'] === 'inactive') {
                    $outcome = 'already_inactive';
                } else {
                    $changes['status'] = 'inactive';
                    $outcome = 'deactivated';
                }
            } elseif ($previousAdminAction === 'demote_to_staff') {
                if ((int) $prevMembership['role_id'] === (int) $staffRole['id']) {
                    $outcome = 'already_staff';
                } else {
                    $changes['role_id'] = $staffRole['id'];
                    $outcome = 'demoted_to_staff';
                }
            }
            if (((int)$targetMembership['role_id'] !== (int)$adminRole['id'] && (new ClinicDutyImpact($db))->blocks($clinicId, $newUserId, $adminRole))
                || ($changes && $prevMembership['status'] === 'active' && (new ClinicDutyImpact($db))->blocks(
                    $clinicId, $previousUserId, isset($changes['role_id']) ? $staffRole : null))) {
                return ['success'=>false, 'code'=>'assigned_visits'];
            }
            if ($changes && !$this->clinicUserModel->update($prevMembership['id'], $changes)) {
                throw new \RuntimeException('Failed to update previous administrator membership');
            }

            // Promote new administrator membership to administrator role (preserve active status)
            $updatedTarget = $this->clinicUserModel->update($targetMembership['id'], [
                'role_id' => $adminRole['id'],
            ]);
            if ($updatedTarget === false) {
                $errors = $this->clinicUserModel->errors();
                throw new \RuntimeException('Failed to promote replacement admin membership: ' . json_encode($errors));
            }

            $this->setDesignatedAdminUserId($clinicId, $newUserId);

            // Audit with explicit actor and transactional fail-closed enforcement (Finding 3)
            $audited = $this->auditService->logEvent('clinic_admin_replaced', [
                'actor_user_id' => $actorUserId,
                'route' => $fromUserProfile
                    ? "/controlplane/users/{$newUserId}/admin/designate"
                    : "/controlplane/clinics/{$clinicId}/admin/replace",
                'method' => 'POST',
                'metadata' => [
                    'additional_role_ids' => [],
                    'previous_additional_role_ids' => $targetMembership ? MembershipReview::clearLinks($db, (int)$targetMembership['id']) : [],
                    'previous_admin_duties' => $changes ? [
                        'previous_additional_role_ids' => MembershipReview::clearLinks($db, (int)$prevMembership['id']),
                        'additional_role_ids' => [],
                    ] : null,
                    'clinic_id' => $clinicId,
                    'actor_user_id' => $actorUserId,
                    'new_user_id' => $newUserId,
                    'new_email' => $newUser['email'] ?? '',
                    'previous_user_id' => $previousUserId,
                    'previous_admin_action' => $previousAdminAction,
                    'previous_admin_outcome' => $outcome,
                    'role_id' => $adminRole['id'],
                    'reason' => $reason ?? 'Replaced by control-plane operator',
                ],
            ], failClosed: true);

            $this->commitMutation($db, $audited, $committing);

            return [
                'success' => true,
                'code' => 'admin_replaced',
                'message' => "Administrator successfully replaced for {$clinic['name']}.",
            ];
        } catch (\Throwable) {
            log_message('error', $committing ? 'CLINIC_ADMIN_REPLACE_COMMIT_UNCERTAIN' : 'CLINIC_ADMIN_REPLACE_FAILED');
            return $committing
                ? ['success' => false, 'code' => 'commit_uncertain', 'clinic_id' => $clinicId]
                : ['success' => false, 'code' => 'system_error'];
        } finally {
            if ($owned && $db->transDepth > 0) {
                $this->rollbackMutation($db);
            }
        }
    }

    public static function supportMatches(int $clinic, int $actor, mixed $token): bool
    {
        $visit = session('platform_review');
        return $actor > 0 && session('global_mode') === true && (int)session('user_id') === $actor
            && is_array($visit) && ($visit['clinic'] ?? null) === $clinic && ($visit['operator'] ?? null) === $actor
            && ($visit['purpose'] ?? null) === 'clinic_support' && ($visit['expires'] ?? 0) > time()
            && is_string($token) && $token !== '' && is_string($visit['id'] ?? null) && hash_equals($visit['id'], $token);
    }

    /**
     * Restore an administrator whose clinic membership or authority is degraded.
     * Restore repairs ONLY the designated administrator (Finding 4).
     * Rejects target mismatches and missing designated settings.
     * Decouples global account activation from clinic restore (Finding 1).
     * Enforces row-level concurrency lock on clinic and membership rows (Finding 3 & Fix 3).
     */
    public function restoreAdministrator(
        int $clinicId,
        int $userId,
        int $actorUserId,
        ?string $reason = null,
        ?int $expectedDesignatedAdminUserId = null,
        bool $fromUserProfile = false,
        string $revision = '',
        ?string $supportVisit = null
    ): array {
        if ($actorUserId <= 0) {
            throw new \InvalidArgumentException('A valid authenticated actor user ID is required.');
        }

        $db = Database::connect();
        if (!$this->canStartMutation($db)) {
            return ['success' => false, 'code' => 'system_error'];
        }
        $clinic = $this->clinicModel->find($clinicId);
        if (!$clinic) {
            return ['success' => false, 'code' => 'clinic_not_found', 'message' => 'Clinic not found.'];
        }

        // Concurrency protection: expectedDesignatedAdminUserId is strictly required (Round 2 Finding 2)
        if ($expectedDesignatedAdminUserId === null || (int) $expectedDesignatedAdminUserId <= 0) {
            return [
                'success' => false,
                'code' => 'missing_expected_admin',
                'message' => 'Expected designated administrator ID is required for concurrency protection.',
            ];
        }

        $owned = $committing = false;
        try {
            // Select only a lock candidate before opening a repeatable-read snapshot.
            // PlanGuard rechecks both IDs under lock before allowing a new seat.
            $candidate = (new ClinicSubscriptionModel($db))->withoutTenantScope()->getCurrentSubscription($clinicId);
            $this->beginMutation($db, $owned);
            $settingRow = $this->lockDesignation($db, $clinicId, $status);

            if ($supportVisit !== null && (!self::supportMatches($clinicId, $actorUserId, $supportVisit)
                || $status !== 'active')) {
                return ['success'=>false, 'code'=>'stale_state'];
            }

            $designatedUserId = $settingRow ? (int) ($settingRow['setting_value'] ?? 0) : 0;
            if ($designatedUserId <= 0) {
                return [
                    'success' => false,
                    'code' => 'no_designated_admin',
                    'message' => 'No designated administrator is recorded for this clinic. Use Assign Administrator instead.',
                ];
            }

            // Restore must repair ONLY the designated administrator (Finding 4)
            if ($designatedUserId !== $userId) {
                return [
                    'success' => false,
                    'code' => 'target_mismatch',
                    'message' => 'The selected user does not match the designated administrator for this clinic. Use Replace Administrator to appoint a different administrator.',
                ];
            }

            // Concurrency / Stale Designated Admin Check (Finding 4)
            if ($expectedDesignatedAdminUserId !== null && (int) $expectedDesignatedAdminUserId !== $designatedUserId) {
                return [
                    'success' => false,
                    'code' => 'stale_state',
                    'message' => 'The designated administrator has changed. Please refresh and try again.',
                ];
            }

            // Lock and re-read user account status inside transaction (Fix 3)
            $accounts = $this->lockAccounts($db, $actorUserId, $userId);
            $userRow = $accounts[$userId] ?? null;
            if (!$userRow) {
                return ['success' => false, 'code' => 'user_not_found', 'message' => 'User not found.'];
            }

            // Global Account Activation Decoupling (Finding 1)
            if ((int) ($userRow['active'] ?? 0) !== 1) {
                return [
                    'success' => false,
                    'code' => 'account_disabled',
                    'message' => 'The user account is deactivated globally. Reactivate the user account in User Management before restoring clinic administrator authority.',
                ];
            }

            // Lock and re-read membership row inside transaction (Fix 3)
            $membership = $db->query(
                'SELECT * FROM clinic_users WHERE clinic_id = ? AND user_id = ? FOR UPDATE',
                [$clinicId, $userId]
            )->getRowArray();

            // A role-only repair already occupies a seat. Check new seats under the clinic lock.
            if (($membership['status'] ?? null) !== 'active') {
                $denial = (new PlanGuard($db))->administratorSeatDenial($clinicId, $candidate ?? [], $supportVisit);
                if ($denial !== null) {
                    return ['success' => false, 'code' => $denial];
                }
            }

            [$adminCandidates, , $roles] = $this->lockEligibility($db, $actorUserId, $userId, $membership);
            $adminRole = $this->selectLockedRole($adminCandidates, self::ADMIN_SLUGS);
            $currentAdmin = $this->getClinicAdministrator($clinicId);
            $currentAdmin['membership'] = $membership;
            if (!$this->reviewed($db, $roles, $accounts, $currentAdmin, $clinicId, $userId, $membership, $revision)) {
                return ['success' => false, 'code' => 'stale_state'];
            }
            if ($currentAdmin['is_healthy']) {
                return ['success' => false, 'code' => 'already_healthy'];
            }
            if ($denial = $this->authorityDenial($db, $accounts, $actorUserId, $userId)) {
                return $denial;
            }

            if ($membership && $membership['status'] === 'active' && (int)$membership['role_id'] !== (int)$adminRole['id']
                && (new ClinicDutyImpact($db))->blocks($clinicId, $userId, $adminRole)) {
                return ['success'=>false, 'code'=>'assigned_visits'];
            }
            if ($membership) {
                $updatedMem = $this->clinicUserModel->update($membership['id'], [
                    'role_id' => $adminRole['id'],
                    'status' => 'active',
                ]);
                if ($updatedMem === false) {
                    $errors = $this->clinicUserModel->errors();
                    throw new \RuntimeException('Failed to update restored admin membership: ' . json_encode($errors));
                }
            } else {
                // If membership was revoked/missing for the designated admin, repair it
                $insertedMem = $this->clinicUserModel->insert([
                    'clinic_id' => $clinicId,
                    'user_id' => $userId,
                    'role_id' => $adminRole['id'],
                    'status' => 'active',
                ]);
                if ($insertedMem === false) {
                    $errors = $this->clinicUserModel->errors();
                    throw new \RuntimeException('Failed to insert restored admin membership: ' . json_encode($errors));
                }
            }

            // Re-assert designated admin in clinic settings
            $this->setDesignatedAdminUserId($clinicId, $userId);

            // Audit with explicit actor and transactional fail-closed enforcement (Finding 3)
            $audited = $this->auditService->logEvent('clinic_admin_restored', [
                'actor_user_id' => $actorUserId,
                'route' => $fromUserProfile
                    ? "/controlplane/users/{$userId}/admin/restore"
                    : "/controlplane/clinics/{$clinicId}/admin/restore",
                'method' => 'POST',
                'metadata' => [
                    'support_visit' => $supportVisit === null ? null : hash('sha256', $supportVisit),
                    'additional_role_ids' => [],
                    'previous_additional_role_ids' => $membership ? MembershipReview::clearLinks($db, (int)$membership['id']) : [],
                    'clinic_id' => $clinicId,
                    'actor_user_id' => $actorUserId,
                    'target_user_id' => $userId,
                    'target_email' => $userRow['email'] ?? '',
                    'role_id' => $adminRole['id'],
                    'reason' => $reason ?? 'Restored by control-plane operator',
                ],
            ], failClosed: true);

            $this->commitMutation($db, $audited, $committing);

            return [
                'success' => true,
                'code' => 'admin_restored',
                'message' => "Administrator successfully restored for {$clinic['name']}.",
            ];
        } catch (\Throwable) {
            log_message('error', $committing ? 'CLINIC_ADMIN_RESTORE_COMMIT_UNCERTAIN' : 'CLINIC_ADMIN_RESTORE_FAILED');
            return $committing
                ? ['success' => false, 'code' => 'commit_uncertain', 'clinic_id' => $clinicId]
                : ['success' => false, 'code' => 'system_error'];
        } finally {
            if ($owned && $db->transDepth > 0) {
                $this->rollbackMutation($db);
            }
        }
    }

    /**
     * Get active eligible users who already belong to this clinic with active membership (Finding 2).
     */
    public function getEligibleUsersForClinic(int $clinicId): array
    {
        $memberships = $this->clinicUserModel
            ->select('clinic_users.*, users.id as uid, users.email, users.username, users.first_name, users.last_name, users.active as user_active, roles.name as role_name,
                roles.slug as role_slug, roles.is_system as role_system, roles.clinic_id as role_clinic_id')
            ->join('users', 'users.id = clinic_users.user_id')
            ->join('roles', 'roles.id = clinic_users.role_id AND (roles.clinic_id IS NULL OR roles.clinic_id = clinic_users.clinic_id)', 'left')
            ->where('clinic_users.clinic_id', $clinicId)
            ->where('clinic_users.status', 'active')
            ->where('users.active', 1)
            ->orderBy('users.email', 'ASC')
            ->findAll();

        $eligible = [];
        $platform = array_flip($this->permissionService->platformAdministratorIds(array_column($memberships, 'uid')));
        foreach ($memberships as $m) {
            $userId = (int) $m['uid'];
            if (isset($platform[$userId])) {
                continue;
            }

            $name = trim(($m['first_name'] ?? '') . ' ' . ($m['last_name'] ?? ''));
            if ($name === '') {
                $name = $m['username'] ?? $m['email'];
            }

            $eligible[] = [
                'id' => $userId,
                'email' => $m['email'] ?? '',
                'username' => $m['username'] ?? '',
                'first_name' => $m['first_name'] ?? '',
                'last_name' => $m['last_name'] ?? '',
                'name' => $name,
                'active' => (int) $m['user_active'],
                'is_member' => true,
                'membership' => array_intersect_key($m, array_flip(['id', 'clinic_id', 'user_id', 'status', 'role_id', 'updated_at'])),
                'membership_status' => $m['status'] ?? null,
                'current_role' => $m['role_name'] ?? null,
                'clinic_role_title' => trim((string)$m['role_name']) === '' ? lang('UserRole.teamRole')
                    : \App\Libraries\RoleLabels::displayName([
                        'name'=>$m['role_name'], 'slug'=>$m['role_slug'],
                        'is_system'=>$m['role_system'], 'clinic_id'=>$m['role_clinic_id'],
                    ]),
            ];
        }

        return $eligible;
    }

    /**
     * Run read-only data integrity audit on clinic administrators across all clinics.
     */
    public function runDataIntegrityAudit(): array
    {
        $clinics = $this->clinicModel->orderBy('id', 'ASC')->findAll();

        $stats = [
            'total_clinics' => count($clinics),
            'healthy_count' => 0,
            'disabled_user_count' => 0,
            'inactive_membership_count' => 0,
            'missing_authority_count' => 0,
            'unassigned_count' => 0,
            'multiple_managers_count' => 0,
            'clinics' => [],
            'anomalies' => [],
        ];

        foreach ($clinics as $c) {
            $clinicId = (int) $c['id'];
            $adminInfo = $this->getClinicAdministrator($clinicId);

            // Count active managers in clinic
            $memberships = $this->clinicUserModel
                ->where('clinic_id', $clinicId)
                ->where('status', 'active')
                ->findAll();

            $managerCount = 0;
            foreach ($memberships as $m) {
                if ($this->isManagerRole((int) ($m['role_id'] ?? 0), clinicId: $clinicId)) {
                    $managerCount++;
                }
            }

            if ($managerCount > 1) {
                $stats['multiple_managers_count']++;
            }

            $stats['clinics'][$clinicId] = [
                'clinic_id' => $clinicId,
                'clinic_name' => $c['name'] ?? '',
                'state' => $adminInfo['state'],
                'is_healthy' => $adminInfo['is_healthy'],
                'admin_user_id' => $adminInfo['admin_user']['id'] ?? null,
                'admin_email' => $adminInfo['admin_email'] ?? null,
                'multiple_managers' => $managerCount > 1,
            ];

            switch ($adminInfo['state']) {
                case self::STATE_HEALTHY:
                    $stats['healthy_count']++;
                    break;
                case self::STATE_DISABLED_USER:
                    $stats['disabled_user_count']++;
                    $stats['anomalies'][] = [
                        'clinic_id' => $clinicId,
                        'clinic_name' => $c['name'],
                        'issue' => 'Designated administrator account is deactivated globally',
                        'admin_user_id' => $adminInfo['user']['id'] ?? null,
                    ];
                    break;
                case self::STATE_INACTIVE_MEMBERSHIP:
                    $stats['inactive_membership_count']++;
                    $stats['anomalies'][] = [
                        'clinic_id' => $clinicId,
                        'clinic_name' => $c['name'],
                        'issue' => 'Administrator membership is marked inactive in clinic',
                        'admin_user_id' => $adminInfo['user']['id'] ?? null,
                    ];
                    break;
                case self::STATE_MISSING_AUTHORITY:
                    $stats['missing_authority_count']++;
                    $stats['anomalies'][] = [
                        'clinic_id' => $clinicId,
                        'clinic_name' => $c['name'],
                        'issue' => 'Assigned user does not hold an administrative role',
                        'admin_user_id' => $adminInfo['user']['id'] ?? null,
                    ];
                    break;
                case self::STATE_UNASSIGNED:
                default:
                    $stats['unassigned_count']++;
                    $stats['anomalies'][] = [
                        'clinic_id' => $clinicId,
                        'clinic_name' => $c['name'],
                        'issue' => 'No administrator assigned to this clinic',
                        'admin_user_id' => null,
                    ];
                    break;
            }
        }

        return $stats;
    }
}
