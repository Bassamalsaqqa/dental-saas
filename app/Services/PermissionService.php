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

    private function blockedDuringArchive($action): bool
    {
        return !in_array($action, ['view','print','export','reports','calendar','patient_balance'], true)
            && class_exists(\App\Filters\SubscriptionFilter::class, false)
            && \App\Filters\SubscriptionFilter::readOnly();
    }

    public function hasPermission($userId, $module, $action)
    {
        if ($this->blockedDuringArchive($action)) return false;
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

        foreach ($this->getActionCandidates($action) as $candidate) {
            if ($this->hasPermissionForAction($userId, $module, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /** Additional payee scope. Callers still check the underlying view or write grant. */
    public function permitsExpense(int $actor, mixed $category): bool
    {
        return !is_string($category) || strtolower(trim($category)) !== 'salaries' || $this->maySeeTeamEarnings($actor);
    }

    public function maySeeTeamEarnings(int $actor): bool
    {
        $role = $this->effectiveRole($actor);
        return $role && (!$role['doctor'] || $this->roleModel->hasPermission($role['id'], 'finance', 'reports'));
    }

    /** Sensitive operations requiring an actual grant, even during platform support. */
    public function hasExplicitGrant(int $actor, string $module, string $action): bool
    {
        return !$this->blockedDuringArchive($action) && $this->hasPermissionForAction($actor, $module, $action);
    }

    protected function hasPermissionForAction($userId, $module, $action)
    {
        $role = $this->effectiveRole((int)$userId);
        if (!$role) return false;
        if ($role['doctor'] && $module === 'finance') {
            return isset($this->grants($role)['finance'][$action]);
        }
        return $this->roleModel->hasPermission($role['id'], $module, $action);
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
        return $role ? [$role['id']] : [];
    }

    private function effectiveRole(int $actor): ?array
    {
        if ($actor <= 0) return null;
        $api = \App\Libraries\ApiRuntimeContext::getUserId() !== null
            || \App\Libraries\ApiRuntimeContext::getClinicId() !== null;
        if ($api) return $this->tenantAuthority($actor, (int)\App\Libraries\ApiRuntimeContext::getClinicId());

        $session = service('session');
        $clinic = (int)($session?->get('active_clinic_id') ?? 0);
        if ($session?->get('global_mode') === true) {
            if (!$this->isSuperAdmin($actor)) return null;
        } elseif (!$clinic || $session?->get('is_impersonating') !== true || !$this->allowsClinicWork($actor, $clinic)) {
            return $this->tenantAuthority($actor, $clinic);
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
        $permissions = [];
        foreach ($this->roleModel->getPermissionsGrouped($role['id']) as $module => $rows) {
            $permissions[$module] = array_column($rows, null, 'action');
        }
        // The original dentist template includes finance.view. It covers a patient's
        // balance, not unrestricted access to the clinic cashbook and payroll.
        if ($role['doctor'] && isset($permissions['finance'])) {
            $permissions['finance'] = self::doctorFinance($permissions['finance']);
        }
        return $permissions;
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
    public function readPermissions(int $actor, array $checks): array
    {
        if ($actor <= 0) {
            return array_fill_keys(array_keys($checks), false);
        }
        if (session('global_mode') === true || session('is_impersonating') === true) {
            return array_map(fn($check) => $this->hasPermission($actor, ...$check), $checks);
        }
        $grants = $this->getUserPermissions($actor);
        return array_map(fn($check) => $this->granted($grants, ...$check), $checks);
    }

    private function granted(array $grants, string $module, string $action): bool
    {
        if ($this->blockedDuringArchive($action)) return false;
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
                    return static fn (string $module, string $action): bool => $allowed;
                }

                if ($isImpersonating && $this->allowsClinicWork($userId, $clinicId)) {
                    return static fn (string $module, string $action): bool => true;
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
        $roles = [];
        foreach ($this->getEffectiveRoleIds($userId) as $roleId) {
            $role = $this->roleModel->find($roleId);
            if ($role) {
                $role['permissions'] = $this->roleModel->getPermissionsGrouped($roleId);
                $roles[] = $role;
            }
        }

        return $roles;
    }

    /**
     * Check if user has role.
     * In tenant context: clinic_users.role_id is sole authority.
     * For super_admin: requires genuine global NULL-clinic assignment.
     */
    public function hasRole($userId, $roleSlug)
    {
        if ($roleSlug === 'super_admin') {
            return $this->isSuperAdmin($userId);
        }

        foreach ($this->getEffectiveRoleIds($userId) as $roleId) {
            $role = $this->roleModel->find($roleId);
            if ($role && ($role['slug'] ?? '') === $roleSlug) {
                return true;
            }
        }

        return false;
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
        return $role && in_array($role['slug'], $roleSlugs, true);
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
