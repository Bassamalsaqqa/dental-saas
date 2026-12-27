<?php

namespace App\Services;

use App\Models\RoleModel;

use CodeIgniter\Database\BaseConnection;

class PermissionService
{
    protected ?BaseConnection $db = null;
    protected $roleModel;
    protected array $actionAliases = [
        'view' => ['read'],
        'read' => ['view'],
        'update' => ['edit'],
        'edit' => ['update'],
    ];

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? \Config\Database::connect();
        $this->roleModel = new RoleModel($this->db);
    }

    /**
     * Resolve active clinic ID respecting context:
     * - Bearer API: exclusively from ApiRuntimeContext
     * - Web: from session active_clinic_id when not in global_mode
     */
    public function resolveCurrentClinicId(): ?int
    {
        if (\App\Libraries\ApiRuntimeContext::getUserId() !== null || \App\Libraries\ApiRuntimeContext::getClinicId() !== null) {
            return \App\Libraries\ApiRuntimeContext::getClinicId();
        }

        $session = service('session');
        if (!$session || $session->get('global_mode') === true) {
            return null;
        }

        $clinicId = (int) ($session->get('active_clinic_id') ?? 0);
        return $clinicId > 0 ? $clinicId : null;
    }

    /**
     * Get validated tenant role ID for a user in a clinic.
     * Enforces active global user, active clinic, active membership,
     * and role clinic_id NULL or matching clinic. Excludes super_admin spoofing.
     */
    public function getTenantRoleId(int $userId, int $clinicId): ?int
    {
        return $this->tenantAuthority($userId, $clinicId)['id'] ?? null;
    }

    private function tenantAuthority(int $userId, int $clinicId): ?array
    {
        if ($userId <= 0 || $clinicId <= 0) {
            return null;
        }

        // Read all tenant authority together, on the caller's connection. Do not
        // memoize: membership, account and role revocations (including writes in
        // an open transaction) must be visible on the very next check.
        $authority = $this->db->table('clinic_users cu')
            ->select('r.*, cu.role_id, u.active AS user_active, c.status AS clinic_status, r.id AS validated_role_id, r.is_active AS role_active, r.slug AS role_slug, r.clinic_id AS role_clinic_id')
            ->join('users u', 'u.id = cu.user_id', 'left')
            ->join('clinics c', 'c.id = cu.clinic_id', 'left')
            ->join('roles r', 'r.id = cu.role_id', 'left')
            ->where('cu.user_id', $userId)
            ->where('cu.clinic_id', $clinicId)
            ->where('cu.status', 'active')
            ->get(1)->getRowArray();

        if (!$authority || (int) ($authority['user_active'] ?? 0) !== 1
            || ($authority['clinic_status'] ?? '') !== 'active'
            || empty($authority['role_id']) || empty($authority['validated_role_id'])
            || (int) ($authority['role_active'] ?? 0) !== 1
            || ($authority['role_slug'] ?? '') === 'super_admin') {
            return null;
        }

        $roleId = (int) $authority['role_id'];
        $roleClinicId = $authority['role_clinic_id'] !== null ? (int) $authority['role_clinic_id'] : null;
        if ($roleClinicId !== null && $roleClinicId !== $clinicId) {
            return null;
        }

        return ['id'=>$roleId, 'slug'=>$authority['role_slug'], 'doctor'=>ProviderDirectoryService::isDoctorRole(
            $authority['role_slug'], (int)($authority['is_doctor'] ?? 0)
        )];
    }

    /** Only ordinary clinical, desk, stock and cashier duties can be added to a primary role. */
    public static function supplementary(array $role, array $grants): bool
    {
        $slug = strtolower(trim($role['slug'] ?? ''));
        if (empty($role['is_active']) || in_array($slug, ['', 'super_admin','practice_manager','clinic_admin'], true)
            || ProviderDirectoryService::isDoctorRole($slug, (int)($role['is_doctor'] ?? 0))) return false;
        foreach ($grants as $module=>$actions) {
            $allowed = match ($module) {
                'dashboard'=>['view','read'],
                'appointments'=>['view','read','create','edit','update','delete','calendar'],
                'finance'=>['view','read','patient_balance','create','edit','update'],
                'patients','examinations','treatments','prescriptions','inventory'=>['view','read','create','edit','update','print'],
                default=>[],
            };
            if (array_diff(array_keys($actions), $allowed)) return false;
        }
        return true;
    }

    /** A second job cannot turn the original doctor's balance grant into ledger or payroll access. */
    public static function combineGrants(bool $doctor, array $primary, array $extras): array
    {
        if ($doctor && isset($primary['finance'])) $primary['finance'] = self::doctorFinance($primary['finance']);
        foreach ($extras as $grants) {
            foreach ($grants as $module=>$actions) {
                // A reviewed cashier duty must supply its own ledger and transaction
                // access. Never pool a doctor's legacy view with another role's write.
                if ($doctor && $module === 'finance'
                    && (!(isset($actions['view']) || isset($actions['read']))
                        || !array_intersect_key($actions, array_flip(['create','edit','update'])))) {
                    $actions = array_intersect_key($actions, ['patient_balance'=>true]);
                }
                if ($actions) $primary[$module] = ($primary[$module] ?? []) + $actions;
            }
        }
        if (self::inArchive()) {
            foreach ($primary as $module=>$actions) {
                $primary[$module] = array_filter($actions, static fn($key)=>!self::blockedDuringArchive($key), ARRAY_FILTER_USE_KEY);
                if (!$primary[$module]) unset($primary[$module]);
            }
        }
        return $primary;
    }

    /** Explicit tenant context for workers and current reads inside write transactions. */
    public function tenantGrants(int $actor, int $clinic, bool $lock = false, bool $nowait = false): array
    {
        return $this->tenantAccess($actor, $clinic, $lock, $nowait)['grants'] ?? [];
    }

    public function tenantAccess(int $actor, int $clinic, bool $lock = false, bool $nowait = false): ?array
    {
        if ($actor <= 0 || $clinic <= 0) return null;
        $query = $this->db->table('clinic_users cu')
            ->select('cu.role_id AS primary_id, r.id AS assigned_id, r.slug AS role_slug, r.is_active AS role_active, r.is_doctor AS doctor_flag, p.*, rp.granted')
            ->join('users u', 'u.id = cu.user_id AND u.active = 1')
            ->join('clinics c', 'c.id = cu.clinic_id')
            ->where(['cu.user_id'=>$actor,'cu.clinic_id'=>$clinic,'cu.status'=>'active','c.status'=>'active']);
        $match = 'r.id = cu.role_id';
        if ($this->db->tableExists('clinic_membership_roles')) {
            $query->join('clinic_membership_roles x', 'x.membership_id = cu.id', 'left');
            $match = '(r.id = cu.role_id OR r.id = x.role_id)';
        }
        $query->join($this->db->prefixTable('roles').' r', $match.' AND (r.clinic_id IS NULL OR r.clinic_id = cu.clinic_id)', 'inner', false)
            ->join('role_permissions rp', 'rp.role_id = r.id AND rp.granted = 1', 'left')
            ->join('permissions p', 'p.id = rp.permission_id', 'left')
            ->where('r.is_active', 1)->where('r.slug !=', 'super_admin')->orderBy('r.id')->orderBy('rp.permission_id');
        // Current reads must block revocation until commit. Readers from unrelated
        // clinics can share the same role and permission definitions.
        $suffix = $lock ? ' LOCK IN SHARE MODE'.($nowait ? ' NOWAIT' : '') : '';
        $rows = $this->db->query($query->getCompiledSelect().$suffix)->getResultArray();
        $primary = (int)($rows[0]['primary_id'] ?? 0);
        $roles = $grants = [];
        foreach ($rows as $row) {
            $id = (int)$row['assigned_id'];
            $roles[$id] = ['slug'=>$row['role_slug'], 'is_doctor'=>$row['doctor_flag'], 'is_active'=>$row['role_active']];
            if (!isset($row['module'])) continue;
            unset($row['primary_id'], $row['assigned_id'], $row['role_slug'], $row['doctor_flag'], $row['role_active']);
            $grants[$id][$row['module']][$row['action']] = $row;
        }
        if (!isset($roles[$primary])) return null;
        $slug = $roles[$primary]['slug'];
        $doctor = ProviderDirectoryService::isDoctorRole($slug, (int)$roles[$primary]['is_doctor']);
        $slugs = [$primary=>$slug];
        $extras = [];
        foreach ($roles as $id=>$role) {
            if ($id === $primary || !self::supplementary($role, $grants[$id] ?? [])) continue;
            $extras[$id] = $grants[$id] ?? [];
            $slugs[$id] = $role['slug'];
        }
        return ['id'=>$primary,'slug'=>$slug,'doctor'=>$doctor,'slugs'=>$slugs,
            'teamFinance'=>self::teamFinance($doctor, $grants[$primary]['finance'] ?? []),
            'grants'=>self::combineGrants($doctor, $grants[$primary] ?? [], $extras)];
    }

    private function isActiveClinic(int $clinicId): bool
    {
        return $clinicId > 0 && $this->db->table('clinics')->where('id', $clinicId)->where('status', 'active')->countAllResults() === 1;
    }

    public function allowsClinicWork(int $actor, int $clinic): bool
    {
        return $actor === (int) session('user_id') && $clinic === (int) session('active_clinic_id')
            && \App\Libraries\ImpersonationVisit::allowsClinicWork(
                session('is_impersonating') === true && $this->isActiveClinic($clinic) && $this->isSuperAdmin($actor)
            );
    }

    /** Schedule writers call this after acquiring the clinic and authority locks. */
    public function schedulingActor(int $clinic, bool $edit = false): ?int
    {
        if (\App\Libraries\ApiRuntimeContext::getUserId() !== null
            || \App\Libraries\ApiRuntimeContext::getClinicId() !== null) {
            return null;
        }
        $auth = new \App\Libraries\IonAuth();
        $actor = (int) $auth->getUserId();
        if (!$auth->loggedIn() || !$this->allowsClinicWork($actor, $clinic)) {
            return null;
        }
        return ((!$edit && $this->hasPermission($actor, 'settings', 'view'))
            || $this->hasPermission($actor, 'settings', 'edit')) ? $actor : null;
    }

    public function getSuperAdminRoleId(): ?int
    {
        $role = $this->roleModel
            ->where('slug', 'super_admin')
            ->where('clinic_id IS NULL', null, false)
            ->where('is_active', 1)
            ->first();

        return $role ? (int) $role['id'] : null;
    }

    private static function inArchive(): bool
    {
        return class_exists(\App\Filters\SubscriptionFilter::class, false)
            && \App\Filters\SubscriptionFilter::readOnly();
    }

    public static function blockedDuringArchive($action): bool
    {
        return !in_array($action, ['view','read','print','export','reports','calendar','patient_balance'], true)
            && self::inArchive();
    }

    public function hasPermission($userId, $module, $action)
    {
        if (self::blockedDuringArchive($action)) return false;
        $isApi = (\App\Libraries\ApiRuntimeContext::getUserId() !== null || \App\Libraries\ApiRuntimeContext::getClinicId() !== null);

        // Platform Super Admin in Global Mode or validated WEB impersonation
        if (!$isApi) {
            $session = service('session');
            $isGlobal = $session && $session->get('global_mode') === true;
            $clinicId = $session ? (int) ($session->get('active_clinic_id') ?? 0) : 0;
            $isImpersonating = $session && $session->get('is_impersonating') === true;

            if ($isGlobal && $this->isSuperAdmin($userId)) {
                return true;
            }

            if ($isImpersonating && $this->allowsClinicWork((int) $userId, $clinicId)) {
                return true;
            }
        }

        if ($this->db->tableExists('clinic_membership_roles')) {
            return $this->granted($this->getUserPermissions($userId), $module, $action);
        }
        foreach ($this->getActionCandidates($action) as $candidate) {
            if ($this->hasPermissionForAction($userId, $module, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /** Additional payee scope. Callers still check the underlying view or write grant. */
    public function permitsExpense(int $actor, mixed $category, string $action = 'view'): bool
    {
        return !is_string($category) || strtolower(trim($category)) !== 'salaries' || $this->maySeeTeamEarnings($actor, $action);
    }

    /** Supplemental finance actions never authorize staff compensation. */
    public static function teamFinance(bool $doctor, array $primaryFinance): array
    {
        return $doctor && !isset($primaryFinance['reports']) ? [] : $primaryFinance;
    }

    public function maySeeTeamEarnings(int $actor, string $action = 'view'): bool
    {
        $role = $this->effectiveRole($actor);
        if (!$role || self::blockedDuringArchive($action)) return false;
        // The legacy path has no second source of grants. Preserve its caller's
        // operation check, including authorized platform support.
        if (!isset($role['teamFinance'])) {
            return !$role['doctor'] || isset($this->grants($role)['finance']['reports']);
        }
        return $this->granted(['finance'=>$role['teamFinance']], 'finance', $action);
    }

    /** Sensitive operations requiring an actual grant, even during platform support. */
    public function hasExplicitGrant(int $actor, string $module, string $action): bool
    {
        return !self::blockedDuringArchive($action) && $this->hasPermissionForAction($actor, $module, $action);
    }

    protected function hasPermissionForAction($userId, $module, $action)
    {
        $role = $this->effectiveRole((int)$userId);
        if (!$role) return false;
        if (!isset($role['grants']) && !($role['doctor'] && $module === 'finance')) {
            return $this->roleModel->hasPermission($role['id'], $module, $action);
        }
        return isset($this->grants($role)[$module][$action]);
    }

    public function getActionCandidates($action)
    {
        $candidates = [$action];
        if (isset($this->actionAliases[$action])) {
            $candidates = array_merge($candidates, $this->actionAliases[$action]);
        }

        return array_unique($candidates);
    }

    public function getEffectiveRoleIds($userId)
    {
        $role = $this->effectiveRole((int)$userId);
        return $role ? array_keys($role['slugs'] ?? [$role['id']=>$role['slug']]) : [];
    }

    private function tenantRole(int $actor, int $clinic): ?array
    {
        return $this->db->tableExists('clinic_membership_roles')
            ? $this->tenantAccess($actor, $clinic) : $this->tenantAuthority($actor, $clinic);
    }

    private function effectiveRole(int $actor): ?array
    {
        if ($actor <= 0) return null;
        $api = \App\Libraries\ApiRuntimeContext::getUserId() !== null
            || \App\Libraries\ApiRuntimeContext::getClinicId() !== null;
        if ($api) return $this->tenantRole($actor, (int)\App\Libraries\ApiRuntimeContext::getClinicId());

        $session = service('session');
        $clinic = (int)($session?->get('active_clinic_id') ?? 0);
        if ($session?->get('global_mode') === true) {
            if (!$this->isSuperAdmin($actor)) return null;
        } elseif (!$clinic || $session?->get('is_impersonating') !== true || !$this->allowsClinicWork($actor, $clinic)) {
            return $this->tenantRole($actor, $clinic);
        }
        $role = $this->getSuperAdminRoleId();
        return $role ? ['id'=>$role, 'slug'=>'super_admin', 'doctor'=>false] : null;
    }

    /**
     * Get user permissions
     */
    public function getUserPermissions($userId)
    {
        $role = $this->effectiveRole((int)$userId);
        return $role ? $this->grants($role) : [];
    }

    private function grants(array $role): array
    {
        if (isset($role['grants'])) return $role['grants'];
        $permissions = [];
        foreach ($this->roleModel->getPermissionsGrouped($role['id']) as $module => $rows) {
            $permissions[$module] = array_column($rows, null, 'action');
        }
        return self::combineGrants($role['doctor'], $permissions, []);
    }

    /** Used both for authorization and to explain a reviewed doctor's role. */
    public static function doctorFinance(array $finance): array
    {
        if (!array_intersect_key($finance, array_flip(['create','edit','update','reports']))) {
            $balance = $finance['patient_balance'] ?? $finance['view'] ?? $finance['read'] ?? null;
            unset($finance['view'], $finance['read']);
            if ($balance) $finance['patient_balance'] = ['action'=>'patient_balance'] + $balance;
        }
        return $finance;
    }

    /** Evaluate one read's related permissions together. Never retain results for a later request or write. */
    public function readPermissions(int $actor, array $checks, bool $patientFinance = false): array
    {
        if ($actor <= 0) {
            return array_fill_keys(array_keys($checks), false);
        }
        if (session('global_mode') === true || session('is_impersonating') === true) {
            return array_map(fn($check) => $this->hasPermission($actor, ...$check), $checks);
        }
        $role = $this->effectiveRole($actor);
        $grants = $role ? $this->grants($role) : [];
        $result = array_map(fn($check) => $this->granted($grants, ...$check), $checks);
        // Only the multi-role tenant reader has the complete primary and combined grants.
        // Legacy and platform callers retain their dedicated checks.
        if ($patientFinance && isset($role['teamFinance'])) {
            $team = ['finance'=>$role['teamFinance']];
            $result['teamView'] = $this->granted($team, 'finance', 'view');
            $result['teamCreate'] = $this->granted($team, 'finance', 'create');
            $result['correctOthers'] = (bool)array_intersect($role['slugs'], ReceiptReplacement::MANAGER_ROLES)
                || (!self::blockedDuringArchive('correct_receipts') && isset($grants['finance']['correct_receipts']));
        }
        return $result;
    }

    public function granted(array $grants, string $module, string $action): bool
    {
        if (self::blockedDuringArchive($action)) return false;
        foreach ($this->getActionCandidates($action) as $candidate) {
            if (isset($grants[$module][$candidate])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Build a presentation-only checker closure from one fresh canonical snapshot.
     * Reuses existing isSuperAdmin(), isActiveClinic(), getUserPermissions(), and
     * getActionCandidates() without caching across renders or requests.
     * Never use for route filters, controllers, API enforcement, or mutations.
     */
    public function createPresentationChecker(int $userId): \Closure
    {
        $deny = static fn (string $module, string $action): bool => false;
        if ($userId <= 0) {
            return $deny;
        }

        try {
            $isApi = (\App\Libraries\ApiRuntimeContext::getUserId() !== null || \App\Libraries\ApiRuntimeContext::getClinicId() !== null);
            if (!$isApi) {
                $session = service('session');
                $isGlobal = $session && $session->get('global_mode') === true;
                $clinicId = $session ? (int) ($session->get('active_clinic_id') ?? 0) : 0;
                $isImpersonating = $session && $session->get('is_impersonating') === true;

                if ($isGlobal) {
                    $allowed = $this->isSuperAdmin($userId);
                    return fn (string $module, string $action): bool => $allowed && !self::blockedDuringArchive($action);
                }

                if ($isImpersonating && $this->allowsClinicWork($userId, $clinicId)) {
                    return fn (string $module, string $action): bool => !self::blockedDuringArchive($action);
                }
            }

            $granted = $this->getUserPermissions($userId);
            return fn(string $module, string $action): bool => $this->granted($granted, $module, $action);
        } catch (\Throwable $e) {
            log_message('error', 'RBAC presentation checker failed: event=RBAC_PRESENTATION_CHECKER_FAILED user_id={user_id} exception={exception}', [
                'user_id' => $userId,
                'exception' => get_class($e),
            ]);
            return $deny;
        }
    }

    /**
     * Get user roles with permissions for effective authority.
     */
    public function getUserRolesWithPermissions($userId)
    {
        $access = $this->effectiveRole((int)$userId);
        if (!$access) return [];
        $roles = [];
        foreach (array_keys($access['slugs'] ?? [$access['id']=>$access['slug']]) as $roleId) {
            $role = $this->roleModel->find($roleId);
            if ($role) {
                $grouped = $this->roleModel->getPermissionsGrouped($roleId);
                $raw = array_map(static fn($rows)=>array_column($rows, null, 'action'), $grouped);
                if ($roleId !== $access['id'] && !self::supplementary($role, $raw)) continue;
                $scope = $roleId === $access['id'] ? self::combineGrants($access['doctor'], $raw, [])
                    : self::combineGrants($access['doctor'], [], [$raw]);
                $role['permissions'] = array_map('array_values', $scope);
                $roles[] = $role;
            }
        }

        return $roles;
    }

    /**
     * Check if user has role.
     * Tenant roles are scoped to one validated membership.
     * For super_admin: requires genuine global NULL-clinic assignment.
     */
    public function hasRole($userId, $roleSlug)
    {
        if ($roleSlug === 'super_admin') {
            return $this->isSuperAdmin($userId);
        }

        $role = $this->effectiveRole((int)$userId);
        return $role && in_array($roleSlug, $role['slugs'] ?? [$role['slug']], true);
    }

    /**
     * Check if user has any of the given roles.
     */
    public function hasAnyRole($userId, $roleSlugs)
    {
        if (empty($roleSlugs)) {
            return false;
        }

        if (in_array('super_admin', $roleSlugs, true) && $this->isSuperAdmin($userId)) {
            return true;
        }

        $role = $this->effectiveRole((int)$userId);
        return $role && array_intersect($role['slugs'] ?? [$role['slug']], $roleSlugs) !== [];
    }

    /**
     * Check if user is admin (delegates to genuine super_admin check).
     */
    public function isAdmin($userId)
    {
        return $this->isSuperAdmin($userId);
    }

    /**
     * Check if user can manage users
     */
    public function canManageUsers($userId)
    {
        return $this->hasPermission($userId, 'users', 'create') || 
               $this->hasPermission($userId, 'users', 'edit') ||
               $this->hasPermission($userId, 'users', 'delete');
    }

    /**
     * Check if user can manage roles
     */
    public function canManageRoles($userId)
    {
        return $this->hasPermission($userId, 'users', 'roles');
    }

    /**
     * Check if user is genuine platform Super Admin.
     * Requires:
     * 1. Active global user (users.active = 1)
     * 2. Active, unexpired assignment in user_roles
     * 3. Role must be slug='super_admin', clinic_id IS NULL, status='active'
     * No recursion, no IonAuth group fallback, exclude spoofed clinic roles.
     */
    public function isSuperAdmin($userId): bool
    {
        $userId = (int) $userId;
        if ($userId <= 0) {
            return false;
        }

        return $this->activePlatformAssignments()->where('ur.user_id', $userId)->countAllResults() > 0;
    }

    /** Display labels for the platform directory. Always authorize actions via isSuperAdmin(). */
    public function platformAdministratorIds(array $userIds): array
    {
        if (!$userIds) return [];
        $rows = $this->activePlatformAssignments()
            ->select('ur.user_id')->distinct()
            ->whereIn('ur.user_id', $userIds)
            ->get()->getResultArray();
        return array_map('intval', array_column($rows, 'user_id'));
    }

    private function activePlatformAssignments()
    {
        return $this->platformAssignments()->where('u.active', 1);
    }

    /** Review only. Includes disabled accounts whose existing grant would take effect on activation. */
    public function platformAdministratorGrantIds(array $userIds): array
    {
        if (!$userIds) return [];
        $rows = $this->platformAssignments()->select('ur.user_id')->distinct()
            ->whereIn('ur.user_id', $userIds)->get()->getResultArray();
        return array_map('intval', array_column($rows, 'user_id'));
    }

    private function platformAssignments()
    {
        $db = $this->db ?? \Config\Database::connect();
        // Check the account and its assignment in the same fresh read.
        return $db->table('user_roles ur')
            ->join('users u', 'u.id = ur.user_id')
            ->join('roles r', 'r.id = ur.role_id')
            ->where('ur.is_active', 1)
            ->where('r.slug', 'super_admin')
            ->where('r.clinic_id IS NULL', null, false)
            ->where('r.is_active', 1)
            ->where('(ur.expires_at IS NULL OR ur.expires_at > CURRENT_TIMESTAMP)', null, false);
    }

    /**
     * Get accessible modules for user
     */
    public function getAccessibleModules($userId)
    {
        $permissions = $this->getUserPermissions($userId);
        return array_keys($permissions);
    }

    /**
     * Get accessible actions for module
     */
    public function getAccessibleActions($userId, $module)
    {
        $permissions = $this->getUserPermissions($userId);
        return isset($permissions[$module]) ? array_keys($permissions[$module]) : [];
    }

    /**
     * Grant user-specific permission override.
     * NOTE: Legacy user_permissions table lacks clinic_id.
     * Per SEC01, rows are retained in the database but denied their use or granting as tenant authority.
     */
    public function grantUserPermission($userId, $permissionId, $assignedBy, $expiresAt = null, $reason = '')
    {
        // Deny granting as tenant authority
        if ($this->resolveCurrentClinicId() !== null) {
            log_message('warning', 'Direct user_permissions grant denied in tenant context for user_id={userId}', ['userId' => $userId]);
            return false;
        }

        $db = $this->db ?? \Config\Database::connect();
        
        // Check if already exists
        $existing = $db->table('user_permissions')
                       ->where('user_id', $userId)
                       ->where('permission_id', $permissionId)
                       ->get()
                       ->getRow();

        if ($existing) {
            // Update existing
            return $db->table('user_permissions')
                     ->where('user_id', $userId)
                     ->where('permission_id', $permissionId)
                     ->update([
                         'granted' => 1,
                         'assigned_by' => $assignedBy,
                         'expires_at' => $expiresAt,
                         'reason' => $reason
                     ]);
        } else {
            // Insert new
            return $db->table('user_permissions')
                     ->insert([
                         'user_id' => $userId,
                         'permission_id' => $permissionId,
                         'granted' => 1,
                         'assigned_by' => $assignedBy,
                         'expires_at' => $expiresAt,
                         'reason' => $reason
                     ]);
        }
    }

    /**
     * Revoke user-specific permission override.
     * NOTE: Legacy user_permissions table lacks clinic_id.
     * Per SEC01, rows are retained in the database but denied their use or granting as tenant authority.
     */
    public function revokeUserPermission($userId, $permissionId, $assignedBy, $reason = '')
    {
        // Deny modifying in tenant context
        if ($this->resolveCurrentClinicId() !== null) {
            log_message('warning', 'Direct user_permissions revoke denied in tenant context for user_id={userId}', ['userId' => $userId]);
            return false;
        }

        $db = $this->db ?? \Config\Database::connect();
        
        // Check if already exists
        $existing = $db->table('user_permissions')
                       ->where('user_id', $userId)
                       ->where('permission_id', $permissionId)
                       ->get()
                       ->getRow();

        if ($existing) {
            // Update existing
            return $db->table('user_permissions')
                     ->where('user_id', $userId)
                     ->where('permission_id', $permissionId)
                     ->update([
                         'granted' => 0,
                         'assigned_by' => $assignedBy,
                         'reason' => $reason
                     ]);
        } else {
            // Insert new (denied)
            return $db->table('user_permissions')
                     ->insert([
                         'user_id' => $userId,
                         'permission_id' => $permissionId,
                         'granted' => 0,
                         'assigned_by' => $assignedBy,
                         'reason' => $reason
                     ]);
        }
    }

    /**
     * Log permission change
     */
    public function logPermissionChange($userId, $action, $performedBy, $roleId = null, $permissionId = null, $ipAddress = null, $userAgent = null)
    {
        $db = $this->db ?? \Config\Database::connect();
        
        return $db->table('permission_audit_log')
                 ->insert([
                     'user_id' => $userId,
                     'action' => $action,
                     'role_id' => $roleId,
                     'permission_id' => $permissionId,
                     'performed_by' => $performedBy,
                     'ip_address' => $ipAddress,
                     'user_agent' => $userAgent
                 ]);
    }

    /**
     * Get permission audit log
     */
    public function getAuditLog($userId = null, $limit = 50)
    {
        $db = $this->db ?? \Config\Database::connect();
        
        $builder = $db->table('permission_audit_log pal')
                     ->select('pal.*, u.first_name, u.last_name, p.performed_by_name')
                     ->join('users u', 'u.id = pal.user_id')
                     ->join('users p', 'p.id = pal.performed_by', 'left');

        if ($userId) {
            $builder->where('pal.user_id', $userId);
        }

        return $builder->orderBy('pal.created_at', 'DESC')
                      ->limit($limit)
                      ->get()
                      ->getResultArray();
    }
}
