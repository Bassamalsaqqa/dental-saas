<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\RecordRevision;
use App\Models\ClinicModel;
use App\Models\ClinicUserModel;
use App\Models\RoleModel;
use App\Models\SettingsModel;
use App\Models\UserModel;
use App\Models\IonAuthModel;
use App\Services\ClinicAdminLifecycleService;
use App\Services\ControlPlaneAuditService;
use App\Services\PermissionService;
use App\Services\PlanGuard;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * Canonical checked membership mutation service.
 *
 * Implements SEC01, SEC02, and SEC03:
 * - Atomic tenant creation with checked results (identity + group + membership + audit)
 * - Row locking with consistent ordering: clinic row first, then target rows
 * - Protects last active clinic manager and designated administrator
 * - Enforces clinic_users as sole tenant role authority (never mutates global user_roles)
 * - Demotion/deactivation immediately removes tenant authority
 * - Explicit actor/session/clinic/mode authorization and in-transaction revalidation
 * - Single owned transaction wrapper rejecting nesting with checked begin, writes, status, commit
 */
class ClinicMembershipService
{
    protected BaseConnection $db;
    protected ClinicModel $clinicModel;
    protected ClinicUserModel $clinicUserModel;
    protected UserModel $userModel;
    protected RoleModel $roleModel;
    protected SettingsModel $settingsModel;
    protected IonAuthModel $ionAuthModel;
    protected ControlPlaneAuditService $auditService;
    protected PermissionService $permissionService;
    protected PlanGuard $planGuard;

    public function __construct(
        ?BaseConnection $db = null,
        ?ClinicModel $clinicModel = null,
        ?ClinicUserModel $clinicUserModel = null,
        ?UserModel $userModel = null,
        ?RoleModel $roleModel = null,
        ?SettingsModel $settingsModel = null,
        ?IonAuthModel $ionAuthModel = null,
        ?ControlPlaneAuditService $auditService = null,
        ?PermissionService $permissionService = null,
        ?PlanGuard $planGuard = null
    ) {
        $this->db = $db ?? Database::connect();
        $this->clinicModel = $clinicModel ?? new ClinicModel($this->db);
        $this->clinicUserModel = $clinicUserModel ?? (new ClinicUserModel($this->db))->withoutTenantScope();
        $this->userModel = $userModel ?? new UserModel($this->db);
        $this->roleModel = $roleModel ?? new RoleModel($this->db);
        $this->settingsModel = $settingsModel ?? (new SettingsModel($this->db))->withoutTenantScope();
        $this->ionAuthModel = $ionAuthModel ?? new IonAuthModel();
        $this->auditService = $auditService ?? new ControlPlaneAuditService(new \App\Models\ControlPlaneAuditModel($this->db));
        $this->permissionService = $permissionService ?? new PermissionService($this->db);
        $this->planGuard = $planGuard ?? new PlanGuard($this->db);
        foreach ([$this->clinicModel, $this->clinicUserModel, $this->userModel, $this->roleModel,
            $this->settingsModel, $this->auditService->getAuditModel()] as $boundModel) {
            if ($boundModel->db !== $this->db) {
                throw new \InvalidArgumentException('Membership models and audit must share the transaction connection.');
            }
        }
    }

    /**
     * Get active database connection.
     */
    public function getDb(): BaseConnection
    {
        return $this->db;
    }

    /**
     * Concise owned transaction runner.
     * Rejects nesting before any writes; checks begin; checks every write/audit via callback;
     * checks transStatus and commit; rolls back on any failure without claiming success.
     *
     * @param callable $callback function(BaseConnection $db): array
     * @return array
     */
    protected function runInTransaction(callable $callback): array
    {
        $db = $this->db;
        if ($db->transDepth !== 0) {
            return [
                'success' => false,
                'code' => 'nested_transaction_rejected',
                'message' => 'Cannot execute membership mutation inside an existing transaction.',
            ];
        }

        try {
            if ($db->transBegin() === false) {
                return [
                    'success' => false,
                    'code' => 'trans_begin_failed',
                    'message' => 'Failed to initialize database transaction.',
                ];
            }
            $result = $callback($db);

            if (!is_array($result) || empty($result['success'])) {
                $db->transRollback();
                return is_array($result) ? $result : [
                    'success' => false,
                    'code' => 'operation_failed',
                    'message' => 'Operation failed.',
                ];
            }

            if ($db->transStatus() === false) {
                $db->transRollback();
                return [
                    'success' => false,
                    'code' => 'trans_status_failed',
                    'message' => 'Transaction status indicated failure.',
                ];
            }

            $committed = $db->transCommit();
            if (!$committed) {
                $db->transRollback();
                return [
                    'success' => false,
                    'code' => 'trans_commit_failed',
                    'message' => 'Database transaction commit failed.',
                ];
            }

            return $result;
        } catch (\Throwable $e) {
            if ($db->transDepth > 0) {
                $db->transRollback();
            }
            log_message('error', 'CLINIC_MEMBERSHIP_TRANSACTION_FAILED');
            return [
                'success' => false,
                'code' => 'transaction_error',
                'message' => 'A database error occurred during membership mutation.',
            ];
        }
    }

    /**
     * Authorize actor before acquiring locks.
     * Must verify:
     * - Actor exists and has active global account
     * - Matches authenticated session actor
     * - Either CP mode (global_mode=true, no impersonation, genuine super_admin)
     *   OR Tenant mode (active_clinic_id matches target clinic, active membership, exact permission)
     */
    public function authorizeActor(int $clinicId, int $actorUserId, string $action): array
    {
        $deny = static fn(string $code): array => ['authorized' => false, 'code' => $code, 'message' => 'Membership operation is not authorized.'];
        if ($clinicId <= 0 || $actorUserId <= 0
            || \App\Libraries\ApiRuntimeContext::getUserId() !== null
            || \App\Libraries\ApiRuntimeContext::getClinicId() !== null) {
            return $deny('unauthenticated');
        }
        $session = service('session');
        $auth = new \App\Libraries\IonAuth();
        if (!$auth->loggedIn() || (int) $auth->getUserId() !== $actorUserId) {
            return $deny('actor_mismatch');
        }
        $actor = $this->userModel->find($actorUserId);
        if (!$actor || (int) ($actor['active'] ?? 0) !== 1) {
            return $deny('actor_inactive');
        }
        $globalMode = $session->get('global_mode');
        if (!in_array($globalMode, [null, false, true], true)) {
            return $deny('invalid_mode');
        }
        $sessionClinicId = (int) ($session->get('active_clinic_id') ?? 0);
        $impersonatedClinicId = (int) ($session->get('impersonated_clinic_id') ?? 0);
        $isImpersonating = $session->get('is_impersonating') === true;
        if ($globalMode === true) {
            if ($sessionClinicId > 0 || $isImpersonating || $impersonatedClinicId > 0
                || !$this->permissionService->isSuperAdmin($actorUserId)) {
                return $deny('cp_authority_required');
            }
            return ['authorized' => true, 'mode' => 'control_plane'];
        }
        if ($sessionClinicId !== $clinicId) {
            return $deny('clinic_context_mismatch');
        }
        $clinic = $this->clinicModel->find($clinicId);
        if (!$clinic || ($clinic['status'] ?? '') !== 'active') {
            return $deny('clinic_inactive');
        }
        if ($isImpersonating || $impersonatedClinicId > 0) {
            if (!$isImpersonating || !$this->permissionService->allowsClinicWork($actorUserId, $clinicId)) {
                return $deny('impersonation_not_permitted');
            }
            return ['authorized' => true, 'mode' => 'web_impersonation'];
        }
        if (!$this->permissionService->getTenantRoleId($actorUserId, $clinicId)
            || !$this->permissionService->hasPermission($actorUserId, 'users', $action)) {
            return $deny('permission_denied');
        }
        return ['authorized' => true, 'mode' => 'tenant'];
    }

    /**
     * Revalidate actor authority inside transaction under lock.
     */
    protected function revalidateActorUnderLock(BaseConnection $db, int $clinicId, int $actorUserId, string $mode, string $action): bool
    {
        $actorUser = $db->query('SELECT id, active FROM users WHERE id = ? FOR UPDATE', [$actorUserId])->getRowArray();
        if (!$actorUser || (int) ($actorUser['active'] ?? 0) !== 1) {
            return false;
        }

        if (in_array($mode, ['control_plane', 'web_impersonation'], true)) {
            return ($mode === 'control_plane' || ((int)session('active_clinic_id') === $clinicId
                && (int)session('user_id') === $actorUserId && session('is_impersonating') === true
                && \App\Libraries\ImpersonationVisit::allowsClinicWork(true)))
                && $this->hasPlatformAssignmentUnderLock($db, $actorUserId);
        }

        // Tenant mode
        $grants = $this->permissionService->tenantGrants($actorUserId, $clinicId, true);
        return $this->permissionService->granted($grants, 'users', $action);
    }

    private function localizeResult(array $result): array
    {
        $result['message'] = lang(self::resultLabel($result));
        return $result;
    }

    public static function resultLabel(array $result): string
    {
        $keys = [
            'existing_account_restricted' => 'existingAccountRestricted',
            'cannot_mutate_platform_account' => 'cannotMutatePlatformAccount',
            'cannot_demote_designated_admin' => 'cannotDemoteDesignatedAdmin',
            'cannot_deactivate_designated_admin' => 'cannotDeactivateDesignatedAdmin',
            'cannot_demote_last_admin' => 'cannotDemoteLastAdmin',
            'cannot_deactivate_last_admin' => 'cannotDemoteLastAdmin',
            'cannot_deactivate_self' => 'cannotDeactivateSelf',
            'cannot_deactivate_last_user' => 'cannotDeactivateLastUser',
            'global_user_inactive' => 'globalUserInactive',
            'plan_quota_exceeded' => 'membershipQuotaExceeded',
            'invalid_role' => 'membershipInvalidRole',
            'membership_inactive' => 'membershipInactiveHelp',
            'membership_changed' => 'membershipChanged',
            'assigned_visits' => 'assignedVisits',
            'login_paused' => 'pausedDuties',
            'paused_primary' => 'pausedPrimary',
        ];
        $key = $keys[$result['code'] ?? ''] ?? (!empty($result['success']) ? 'membershipSaved' : 'membershipOperationDenied');
        return 'UserRole.' . $key;
    }

    protected function assertUserSeatAvailable(int $clinicId, string $action): void
    {
        $decision = $this->planGuard->assertQuota($clinicId, 'users_max', 1, ['action' => $action]);
        if (is_array($decision) && ($decision['allowed'] ?? true) === false) {
            throw new \RuntimeException('Clinic user quota exceeded.');
        }
    }

    protected function hasPlatformAssignmentUnderLock(BaseConnection $db, int $userId): bool
    {
        return $db->query(
            "SELECT ur.id FROM user_roles ur JOIN roles r ON r.id = ur.role_id
             WHERE ur.user_id = ? AND ur.is_active = 1 AND r.slug = 'super_admin'
               AND r.clinic_id IS NULL AND r.is_active = 1
               AND (ur.expires_at IS NULL OR ur.expires_at > NOW()) FOR UPDATE",
            [$userId]
        )->getRowArray() !== null;
    }

    /** Lock the clinic and recheck authority before touching the target or role. */
    private function lockMembershipContext(
        BaseConnection $db, int $clinic, int $actor, string $mode, string $action,
        string $denial = 'Actor authority could not be verified under lock.'
    ): array {
        $row = $db->query('SELECT status, name FROM clinics WHERE id = ? FOR UPDATE', [$clinic])->getRowArray();
        if (($row['status'] ?? '') !== 'active') {
            return ['success'=>false, 'code'=>'clinic_inactive', 'message'=>'Clinic is not active.'];
        }
        if (!$this->revalidateActorUnderLock($db, $clinic, $actor, $mode, $action)) {
            return ['success'=>false, 'code'=>'actor_authority_revoked', 'message'=>$denial];
        }
        return ['success'=>true, 'name'=>$row['name'] ?? null];
    }

    protected function mutableTargetUnderLock(BaseConnection $db, int $targetUserId): ?array
    {
        $user = $db->query('SELECT id, active FROM users WHERE id = ? FOR UPDATE', [$targetUserId])->getRowArray();
        if (!$user) {
            return ['success' => false, 'code' => 'user_not_found', 'message' => 'User not found.'];
        }
        if ((int) $user['active'] === 1 && $this->hasPlatformAssignmentUnderLock($db, $targetUserId)) {
            return ['success' => false, 'code' => 'cannot_mutate_platform_account', 'message' => 'Platform account membership is protected.'];
        }
        return null;
    }

    /** A clinic may not administer another clinic's person or platform privileges. */
    public function localDoctor(int $clinic, int $user, bool $lock = false): bool
    {
        return $this->soleDoctorMembership($clinic, $user, 'active', $lock) !== null;
    }

    private function soleDoctorMembership(int $clinic, int $user, string $status, bool $lock): ?array
    {
        $suffix = $lock ? ' FOR UPDATE' : '';
        $memberships = $this->db->query("SELECT id, clinic_id, user_id, role_id, status, updated_at FROM clinic_users WHERE user_id=?$suffix", [$user])->getResultArray();
        return count($memberships) === 1 && (int) $memberships[0]['clinic_id'] === $clinic
            && $memberships[0]['status'] === $status && !$this->isManagerRole((int) $memberships[0]['role_id'])
            && !$this->db->query("SELECT id FROM user_roles WHERE user_id=?$suffix", [$user])->getRowArray()
            && !$this->db->query("SELECT ug.user_id FROM users_groups ug JOIN groups g ON g.id=ug.group_id
                WHERE ug.user_id=? AND g.name<>'members'$suffix", [$user])->getRowArray()
            ? $memberships[0] : null;
    }

    public function manageDoctor(int $clinic, int $user, int $actor, string $action, array $input): array
    {
        $denied = ['success'=>false, 'message'=>lang('UserRole.membershipOperationDenied')];
        $auth = $this->authorizeActor($clinic, $actor, 'edit');
        $mode = $auth['mode'] ?? '';
        if (!in_array($mode, ['tenant', 'web_impersonation'], true) || $user === $actor || !in_array($action, ['details','grant','disable','resume'], true)) {
            return $denied;
        }
        return $this->runInTransaction(function (BaseConnection $db) use ($clinic, $user, $actor, $action, $input, $denied, $mode) {
            if (!$db->query("SELECT id FROM clinics WHERE id=? AND status='active' FOR UPDATE", [$clinic])->getRowArray()
                || !$this->revalidateActorUnderLock($db, $clinic, $actor, $mode, 'edit')
                || ($action !== 'details' && !$this->revalidateActorUnderLock($db, $clinic, $actor, $mode, 'create'))) return $denied;
            $target = $db->query('SELECT id, first_name, last_name, phone, email, password, active, activation_code, activation_selector
                FROM users WHERE id=? FOR UPDATE', [$user])->getRowArray();
            $membership = $this->soleDoctorMembership($clinic, $user, 'active', true);
            if (!$target || !$membership || !(new ProviderDirectoryService($db))->bookableForAccountChange($clinic, $user)) return $denied;
            if ($action === 'grant' || $action === 'resume'
                || ($action === 'disable' && MembershipReview::links([(int)$membership['id']], $db, true))) {
                $role = $db->query('SELECT * FROM roles WHERE id=? AND is_active=1 AND (clinic_id IS NULL OR clinic_id=?) LOCK IN SHARE MODE',
                    [$membership['role_id'], $clinic])->getRowArray();
                $revision = $input['record_revision'] ?? null;
                if (!$role || !is_string($revision) || !MembershipReview::matches($db, $membership, $revision,
                    activationRole: $this->lockedRoleRevision($role), links: $links)) {
                    return ['success'=>false, 'message'=>lang('Studio.recordNeedsReview')];
                }
            }

            if ($action === 'details') {
                if (!RecordRevision::matches($input['record_revision'] ?? null, UserModel::contactRevision($clinic, $target))) {
                    return ['success'=>false, 'message'=>lang('CredentialForm.contactChanged')];
                }
                $values = [];
                foreach (['first_name','last_name','phone'] as $field) {
                    $value = $input[$field] ?? null;
                    if (!is_string($value) || ($field === 'phone' ? mb_strlen($value)>20 : (mb_strlen(trim($value))<2 || mb_strlen($value)>50))) return $denied;
                    $values[$field] = trim($value);
                }
            } elseif ($action === 'grant') {
                if ($target['email'] !== null || $target['password'] !== null || $target['active']) return $denied;
                $email = strtolower(trim($input['email']));
                $password = $input['password'];
                if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email)>254 || strlen($password)<8
                    || $password !== $input['password_confirm']) return $denied;
                if ($db->query('SELECT id FROM users WHERE email=? FOR UPDATE', [$email])->getRowArray()) {
                    return ['success'=>false, 'message'=>lang('UserRole.existingAccountRestricted')];
                }
                $hash = $this->ionAuthModel->hashPassword($password, $email);
                if (!$hash || !$this->assignMemberGroup($user)) return $denied;
                $values = ['username'=>$email,'email'=>$email,'password'=>$hash,'active'=>1];
            } else {
                if (!$target['email'] || !$target['password'] || $target['activation_code'] !== null || $target['activation_selector'] !== null || (bool) $target['active'] !== ($action === 'disable')) return $denied;
                if ($action === 'resume' && !$this->disabledHere($clinic, $user, true)) return $denied;
                if ($action === 'resume' && $links && ($input['clear_paused_duties'] ?? null) !== '1') {
                    return ['success'=>false, 'message'=>lang('UserRole.reviewPausedDuties')];
                }
                if ($action === 'disable') {
                    if ($this->countActiveUsers($clinic, $db) < 2
                        || !$db->query('UPDATE api_tokens SET expires_at=UTC_TIMESTAMP() WHERE user_id=?
                            AND (expires_at IS NULL OR expires_at>UTC_TIMESTAMP())', [$user])) return $denied;
                }
                $values = ['active'=>(int) ($action === 'resume'), 'remember_selector'=>null, 'remember_code'=>null,
                    'forgotten_password_selector'=>null, 'forgotten_password_code'=>null, 'forgotten_password_time'=>null];
            }
            $removed = $action === 'details' ? [] : MembershipReview::clearLinks($db, (int)$membership['id']);
            if (!$db->table('users')->where('id', $user)->update($values + ['updated_at'=>time()])
                || !$this->auditService->logEvent('doctor_'.$action, [
                    'actor_user_id'=>$actor, 'route'=>"/users/$user/doctor", 'method'=>'POST',
                    'metadata'=>['clinic_id'=>$clinic, 'target_user_id'=>$user, 'status_audit_version'=>1]
                        + ($action === 'details' ? [] : ['previous_additional_role_ids'=>$removed, 'additional_role_ids'=>[]]),
                ], true)) return $denied;
            return ['success'=>true, 'message'=>lang('DoctorScheduleSettings.doctorSaved')];
        });
    }

    public function disabledHere(int $clinic, int $user, bool $lock = false): bool
    {
        // Older platform toggles could commit without an audit. Only trust new suspensions.
        $query = $this->db->table('control_plane_audits')
            ->whereIn('route', ["/users/$user/doctor", "/controlplane/users/$user/toggle-status"])
            ->whereIn('event_type', ['doctor_disable','doctor_resume','user_status_toggle'])
            ->orderBy('id','DESC')->limit(1)->getCompiledSelect();
        $last = $this->db->query($query . ($lock ? ' FOR UPDATE' : ''))->getRowArray();
        $metadata = json_decode($last['metadata_json'] ?? '', true);
        return ($last['event_type'] ?? '') === 'doctor_disable'
            && $last['route'] === "/users/$user/doctor"
            && ($metadata['status_audit_version'] ?? null) === 1
            && ($metadata['target_user_id'] ?? null) === $user
            && ($metadata['clinic_id'] ?? null) === $clinic;
    }

    public function canReturnWithoutLogin(int $clinic, int $user, bool $lock = false): bool
    {
        $suffix = $lock ? ' FOR UPDATE' : '';
        $row = $this->db->query("SELECT active, email, password, activation_code, activation_selector
            FROM users WHERE id=?$suffix", [$user])->getRowArray();
        return $row && (string) $row['active'] === '0' && $row['email'] && $row['password']
            && $row['activation_code'] === null && $row['activation_selector'] === null
            && (new ProviderDirectoryService($this->db))->qualifiesForReturn($clinic, $user, $lock)
            && $this->soleDoctorMembership($clinic, $user, 'inactive', $lock)
            && $this->disabledHere($clinic, $user, $lock);
    }

    private function assignMemberGroup(int $user): bool
    {
        $group = $this->db->table('groups')->where('name', 'members')->get()->getRowArray();
        return $group && $this->db->table('users_groups')->insert(['user_id'=>$user,'group_id'=>(int) $group['id']]);
    }

    /**
     * Check if a role is a clinic management role.
     */
    public function isManagerRole(int $roleId): bool
    {
        if ($roleId <= 0) {
            return false;
        }

        $role = $this->roleModel->find($roleId);
        if (!$role) {
            return false;
        }

        return in_array($role['slug'] ?? '', ['practice_manager', 'clinic_admin'], true);
    }

    /**
     * Count eligible ACTIVE clinic managers with active global accounts.
     */
    public function countActiveManagers(int $clinicId, int $excludeUserId = 0, ?BaseConnection $db = null): int
    {
        $conn = $db ?? $this->db;
        $builder = $conn->table('clinic_users cu')
            ->join('roles r', 'r.id = cu.role_id')
            ->join('users u', 'u.id = cu.user_id')
            ->where('cu.clinic_id', $clinicId)
            ->where('cu.status', 'active')
            ->where('u.active', 1)
            ->where('r.is_active', 1)
            ->whereIn('r.slug', ['practice_manager', 'clinic_admin'])
            ->groupStart()->where('r.clinic_id', null)->orWhere('r.clinic_id', $clinicId)->groupEnd();

        if ($excludeUserId > 0) {
            $builder->where('cu.user_id !=', $excludeUserId);
        }

        return $builder->countAllResults();
    }

    /**
     * Count eligible ACTIVE users with active global accounts in clinic.
     */
    public function countActiveUsers(int $clinicId, ?BaseConnection $db = null): int
    {
        $conn = $db ?? $this->db;
        return $conn->table('clinic_users cu')
            ->join('users u', 'u.id = cu.user_id')
            ->join('roles r', 'r.id = cu.role_id')
            ->where('r.is_active', 1)->where('r.slug !=', 'super_admin')
            ->groupStart()->where('r.clinic_id', null)->orWhere('r.clinic_id', $clinicId)->groupEnd()
            ->where('cu.clinic_id', $clinicId)
            ->where('cu.status', 'active')
            ->where('u.active', 1)
            ->countAllResults();
    }

    /**
     * Atomically create a new identity + members group + clinic membership.
     * Refuses existing global identity without modifying any fields (SEC02).
     */
    public function createMemberWithIdentity(int $clinicId, array $userData, int $roleId, int $actorUserId, bool $withoutLogin = false): array
    {
        if ($this->db->transDepth !== 0) {
            return $this->localizeResult(['success' => false, 'code' => 'nested_transaction_rejected']);
        }
        return $this->localizeResult($this->performCreateMemberWithIdentity($clinicId, $userData, $roleId, $actorUserId, $withoutLogin));
    }

    protected function performCreateMemberWithIdentity(int $clinicId, array $userData, int $roleId, int $actorUserId, bool $withoutLogin = false): array
    {
        $email = strtolower(trim((string) ($userData['email'] ?? '')));
        if (!$withoutLogin && ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            return [
                'success' => false,
                'code' => 'invalid_email',
                'message' => 'A valid email address is required.',
            ];
        }

        $password = (string) ($userData['password'] ?? '');
        if (!$withoutLogin && strlen($password) < 8) {
            return [
                'success' => false,
                'code' => 'invalid_password',
                'message' => 'Password must be at least 8 characters long.',
            ];
        }

        $firstName = trim((string) ($userData['first_name'] ?? ''));
        $lastName = trim((string) ($userData['last_name'] ?? ''));
        if ($firstName === '' || $lastName === '') {
            return [
                'success' => false,
                'code' => 'invalid_name',
                'message' => 'First and last name are required.',
            ];
        }

        // 1. Authorize actor
        $auth = $this->authorizeActor($clinicId, $actorUserId, 'create');
        if (!$auth['authorized']) {
            return [
                'success' => false,
                'code' => $auth['code'] ?? 'unauthorized',
                'message' => $auth['message'] ?? 'Unauthorized.',
            ];
        }

        // 2. Validate Clinic
        $clinic = $this->clinicModel->find($clinicId);
        if (!$clinic || ($clinic['status'] ?? '') !== 'active') {
            return [
                'success' => false,
                'code' => 'invalid_clinic',
                'message' => 'Clinic not found or inactive.',
            ];
        }

        // 3. Preliminary Role Check
        $role = $this->roleModel->findAssignableRoleById($roleId, $clinicId, true);
        if (!$role || ($role['slug'] ?? '') === 'super_admin') {
            return [
                'success' => false,
                'code' => 'invalid_role',
                'message' => 'Invalid role selected for this clinic.',
            ];
        }

        // 4. Pre-transaction check: refuse existing global identity
        $existing = $withoutLogin ? null : $this->userModel->where('email', $email)->first();
        if ($existing) {
            return [
                'success' => false,
                'code' => 'existing_account_restricted',
                'message' => lang('UserRole.existingAccountRestricted'),
            ];
        }

        // 5. Pre-transaction Quota Check
        try {
            $this->assertUserSeatAvailable($clinicId, 'user_create');
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'code' => 'plan_quota_exceeded',
                'message' => 'Clinic user quota exceeded.',
            ];
        }

        return $this->runInTransaction(function (BaseConnection $db) use ($clinicId, $userData, $roleId, $actorUserId, $auth, $email, $password, $firstName, $lastName, $withoutLogin) {
            $access = $this->lockMembershipContext($db, $clinicId, $actorUserId, $auth['mode'], 'create');
            if (!$access['success']) {
                return $access;
            }

            // Revalidate role under lock
            $lockedRole = $db->query('SELECT * FROM roles WHERE id = ? LOCK IN SHARE MODE', [$roleId])->getRowArray();
            if (!$lockedRole || (($withoutLogin || !empty($userData['doctor_only'])) && !ProviderDirectoryService::isDoctorRole($lockedRole['slug'], (int) $lockedRole['is_doctor']))
                || (int) ($lockedRole['is_active'] ?? 0) !== 1 || ($lockedRole['slug'] ?? '') === 'super_admin') {
                return [
                    'success' => false,
                    'code' => 'invalid_role',
                    'message' => 'Role is not assignable or inactive.',
                ];
            }
            if ($lockedRole['clinic_id'] !== null && (int) $lockedRole['clinic_id'] !== $clinicId) {
                return [
                    'success' => false,
                    'code' => 'invalid_role_clinic',
                    'message' => 'Role belongs to another clinic.',
                ];
            }
            if (!RecordRevision::matches($userData['role_revision'] ?? null, $this->lockedRoleRevision($lockedRole))) {
                return self::changed();
            }

            $extras = $userData['additional_roles'] ?? [];
            if (($withoutLogin && $extras) || !$this->reviewedExtras($clinicId, $roleId, $extras)) return self::changed();

            // Revalidate quota under clinic serialization
            try {
                $this->assertUserSeatAvailable($clinicId, 'user_create');
            } catch (\Throwable $e) {
                return [
                    'success' => false,
                    'code' => 'plan_quota_exceeded',
                    'message' => 'Clinic user quota exceeded.',
                ];
            }

            // Revalidate email under lock to eliminate race conditions
            $lockedExisting = $withoutLogin ? null : $db->query('SELECT id FROM users WHERE email = ? FOR UPDATE', [$email])->getRowArray();
            if ($lockedExisting) {
                return [
                    'success' => false,
                    'code' => 'existing_account_restricted',
                    'message' => lang('UserRole.existingAccountRestricted'),
                ];
            }

            // Hash password compatible with IonAuth
            $passwordHash = $withoutLogin ? null : $this->ionAuthModel->hashPassword($password, $email);
            if ($passwordHash === false) {
                return [
                    'success' => false,
                    'code' => 'password_hashing_failed',
                    'message' => 'Failed to securely hash password.',
                ];
            }

            $userPayload = [
                'ip_address' => '127.0.0.1',
                'username' => $withoutLogin ? null : $email,
                'password' => $passwordHash,
                'email' => $withoutLogin ? null : $email,
                'created_on' => time(),
                'active' => $withoutLogin ? 0 : 1,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'company' => $access['name'],
                'phone' => $userData['phone'] ?? null,
                'department' => $userData['department'] ?? null,
                'hire_date' => ($userData['hire_date'] ?? '') ?: null,
                'updated_at' => time(),
            ];

            $userInserted = $db->table('users')->insert($userPayload);
            if (!$userInserted) {
                return [
                    'success' => false,
                    'code' => 'user_creation_failed',
                    'message' => 'Failed to create user account.',
                ];
            }
            $newUserId = (int) $db->insertID();

            if (!$withoutLogin && !$this->assignMemberGroup($newUserId)) {
                return ['success'=>false, 'code'=>'group_assignment_failed', 'message'=>lang('UserRole.membershipOperationDenied')];
            }

            // Insert membership into clinic_users
            $membershipInserted = $db->table('clinic_users')->insert([
                'clinic_id' => $clinicId,
                'user_id' => $newUserId,
                'role_id' => $roleId,
                'status' => 'active',
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            if (!$membershipInserted) {
                return [
                    'success' => false,
                    'code' => 'membership_creation_failed',
                    'message' => 'Failed to create clinic membership.',
                ];
            }

            $this->addExtras((int)$db->insertID(), $extras);
            $auditSuccess = $this->auditService->logEvent('clinic_member_create', [
                'actor_user_id' => $actorUserId,
                'route' => '/users/store',
                'method' => 'POST',
                'metadata' => [
                    'target_user_id' => $newUserId,
                    'clinic_id' => $clinicId,
                    'role_id' => $roleId,
                    'previous_additional_role_ids' => [],
                    'additional_role_ids' => array_keys($extras),
                    'role_slug' => $lockedRole['slug'] ?? null,
                ],
            ], true);

            if (!$auditSuccess) {
                return [
                    'success' => false,
                    'code' => 'audit_failed',
                    'message' => 'Failed to record audit log.',
                ];
            }

            return [
                'success' => true,
                'user_id' => $newUserId,
                'message' => 'User created successfully.',
            ];
        });
    }

    /** Lock definitions in ID order and compare exactly the grants offered with each checkbox. */
    private function reviewedExtras(int $clinic, int $primary, array $extras): bool
    {
        if (!$extras) return true;
        if (isset($extras[$primary]) || !$this->db->tableExists('clinic_membership_roles')) return false;
        foreach ($extras as $id=>$revision) {
            if (!is_int($id) || $id <= 0 || !is_string($revision)) return false;
        }
        $roles = $this->db->query('SELECT * FROM roles WHERE id IN ? AND (clinic_id IS NULL OR clinic_id = ?)
            ORDER BY id LOCK IN SHARE MODE', [array_keys($extras), $clinic])->getResultArray();
        if (count($roles) !== count($extras)) return false;
        $choices = [];
        $current = MembershipReview::roles($roles, $this->db, choices: $choices, lock: true);
        foreach ($extras as $id=>$revision) {
            if (!$choices[$id]['extra'] || !RecordRevision::matches($revision, $current[$id])) return false;
        }
        return true;
    }

    private function addExtras(int $membership, array $extras): void
    {
        if (!$extras) return;
        $rows = array_map(static fn($id)=>['membership_id'=>$membership,'role_id'=>$id], array_keys($extras));
        if ($this->db->table('clinic_membership_roles')->insertBatch($rows) !== count($rows)) {
            throw new \RuntimeException('Could not assign additional roles.');
        }
    }

    private function lockedRoleRevision(array $role): string
    {
        return MembershipReview::roles([$role], $this->db, lock: true)[$role['id']];
    }

    private static function changed(): array
    {
        return ['success' => false, 'requires_review' => true, 'code' => 'membership_changed'];
    }

    /**
     * Replace a member's role in clinic_users.
     * Protects last active clinic manager and designated administrator (SEC03).
     * Never mutates global user_roles.
     */
    public function replaceRole(int $clinicId, int $targetUserId, int $newRoleId, int $actorUserId, string $revision, string $roleRevision, ?array $extras = null, bool $keepExtras = false): array
    {
        if ($this->db->transDepth !== 0) {
            return $this->localizeResult(['success' => false, 'code' => 'nested_transaction_rejected']);
        }
        return $this->localizeResult($this->performReplaceRole($clinicId, $targetUserId, $newRoleId, $actorUserId, $revision, $roleRevision, $extras, $keepExtras));
    }

    protected function performReplaceRole(int $clinicId, int $targetUserId, int $newRoleId, int $actorUserId, string $revision, string $roleRevision, ?array $extras = null, bool $keepExtras = false): array
    {
        // 1. Authorize actor
        $auth = $this->authorizeActor($clinicId, $actorUserId, 'edit');
        if (!$auth['authorized']) {
            return [
                'success' => false,
                'code' => $auth['code'] ?? 'unauthorized',
                'message' => $auth['message'] ?? 'Unauthorized.',
            ];
        }

        // 2. Protect genuine platform accounts
        if ($this->permissionService->isSuperAdmin($targetUserId)) {
            return [
                'success' => false,
                'code' => 'cannot_mutate_platform_account',
                'message' => 'Cannot modify membership of a platform super administrator account.',
            ];
        }

        // 3. Preliminary Role Check
        $role = $this->roleModel->findAssignableRoleById($newRoleId, $clinicId, true);
        if (!$role || ($role['slug'] ?? '') === 'super_admin') {
            return [
                'success' => false,
                'code' => 'invalid_role',
                'message' => 'Invalid role selected for this clinic.',
            ];
        }

        return $this->runInTransaction(function (BaseConnection $db) use ($clinicId, $targetUserId, $newRoleId, $actorUserId, $auth, $revision, $roleRevision, $extras, $keepExtras) {
            $access = $this->lockMembershipContext($db, $clinicId, $actorUserId, $auth['mode'], 'edit');
            if (!$access['success']) {
                return $access;
            }

            if ($failure = $this->mutableTargetUnderLock($db, $targetUserId)) {
                return $failure;
            }

            // Revalidate new role under lock
            $lockedRole = $db->query('SELECT * FROM roles WHERE id = ? LOCK IN SHARE MODE', [$newRoleId])->getRowArray();
            $target = $db->query('SELECT email, active FROM users WHERE id = ? FOR UPDATE', [$targetUserId])->getRowArray();
            if (!$target || !$lockedRole || ($target['email'] === null && !ProviderDirectoryService::isDoctorRole($lockedRole['slug'], (int) $lockedRole['is_doctor']))
                || (int) ($lockedRole['is_active'] ?? 0) !== 1 || ($lockedRole['slug'] ?? '') === 'super_admin'
                || ($lockedRole['clinic_id'] !== null && (int) $lockedRole['clinic_id'] !== $clinicId)) {
                return [
                    'success' => false,
                    'code' => 'invalid_role',
                    'message' => 'Role is not assignable or inactive.',
                ];
            }

            // Lock membership row
            $membership = $db->query('SELECT * FROM clinic_users WHERE clinic_id = ? AND user_id = ? FOR UPDATE', [$clinicId, $targetUserId])->getRowArray();
            if (!$membership) {
                return [
                    'success' => false,
                    'code' => 'membership_not_found',
                    'message' => 'User membership not found in this clinic.',
                ];
            }

            if (($membership['status'] ?? '') !== 'active') {
                return [
                    'success' => false,
                    'code' => 'membership_inactive',
                    'message' => 'Cannot modify role on an inactive membership.',
                ];
            }

            $currentRoleId = (int) ($membership['role_id'] ?? 0);
            if (!MembershipReview::matches($db, $membership, $revision, links: $before)
                || !RecordRevision::matches($roleRevision, $this->lockedRoleRevision($lockedRole))) {
                return self::changed();
            }

            $mid = (int)$membership['id'];
            if ($keepExtras) {
                if ($auth['mode'] !== 'control_plane' || $extras !== null) return self::changed();
                // The reviewed, locked set is the only source for a Control Plane carry-forward.
                $extras = $before;
                unset($extras[$newRoleId]);
            }
            // A paused login may still have an active roster membership. Never apply an old duty form.
            if ((int)$target['active'] !== 1 && !$keepExtras && ($extras || ($before && $auth['mode'] !== 'control_plane'))) {
                return ['success'=>false, 'requires_review'=>true, 'code'=>$extras ? 'login_paused' : 'paused_primary'];
            }
            if (($before && $extras === null) || ($extras && empty($target['email']))
                || !$this->reviewedExtras($clinicId, $newRoleId, $extras ?? [])) return self::changed();
            $extras ??= [];
            if ($targetUserId === $actorUserId) {
                // Reordering checkboxes is harmless. Clearing an existing set is a change.
                return $currentRoleId === $newRoleId && count($extras) === count($before) && !array_diff_key($before, $extras)
                    ? ['success' => true, 'code' => 'role_unchanged']
                    : ['success' => false, 'code' => 'cannot_change_own_role'];
            }
            $isCurrentManager = $this->isManagerRole($currentRoleId);
            $isNewManager = $this->isManagerRole($newRoleId);

            // Demoting from manager to non-manager
            if ($isCurrentManager && !$isNewManager) {
                // Correct column: setting_value
                $setting = $db->query(
                    'SELECT setting_value FROM settings WHERE clinic_id = ? AND setting_key = ? FOR UPDATE',
                    [$clinicId, ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN]
                )->getRowArray();

                if ($setting && (int) ($setting['setting_value'] ?? 0) === $targetUserId) {
                    return [
                        'success' => false,
                        'code' => 'cannot_demote_designated_admin',
                        'message' => lang('UserRole.cannotDemoteLastAdmin'),
                    ];
                }

                $otherManagers = $this->countActiveManagers($clinicId, $targetUserId, $db);
                if ($otherManagers <= 0) {
                    return [
                        'success' => false,
                        'code' => 'cannot_demote_last_admin',
                        'message' => lang('UserRole.cannotDemoteLastAdmin'),
                    ];
                }
            }

            if ($currentRoleId !== $newRoleId && (new ClinicDutyImpact($db))->blocks($clinicId, $targetUserId, $lockedRole)) {
                return ['success'=>false, 'code'=>'assigned_visits'];
            }

            $updated = $db->table('clinic_users')
                ->where('id', $membership['id'])
                ->update([
                    'role_id' => $newRoleId,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

            if (!$updated) {
                return [
                    'success' => false,
                    'code' => 'update_failed',
                    'message' => 'Failed to update membership role.',
                ];
            }

            $removed = array_keys(array_diff_key($before, $extras));
            if ($removed && !$db->table('clinic_membership_roles')->where('membership_id',$mid)->whereIn('role_id',$removed)->delete()) {
                throw new \RuntimeException('Could not revoke additional roles.');
            }
            $this->addExtras($mid, array_diff_key($extras, $before));
            $auditSuccess = $this->auditService->logEvent('clinic_member_role_update', [
                'actor_user_id' => $actorUserId,
                'route' => '/users/' . $targetUserId . '/role',
                'method' => 'POST',
                'metadata' => [
                    'target_user_id' => $targetUserId,
                    'clinic_id' => $clinicId,
                    'previous_additional_role_ids' => array_keys($before),
                    'additional_role_ids' => array_keys($extras),
                    'previous_role_id' => $currentRoleId,
                    'new_role_id' => $newRoleId,
                    'new_role_slug' => $lockedRole['slug'] ?? null,
                ],
            ], true);

            if (!$auditSuccess) {
                return [
                    'success' => false,
                    'code' => 'audit_failed',
                    'message' => 'Audit logging failed.',
                ];
            }

            return [
                'success' => true,
                'role_id' => $newRoleId,
                'message' => 'Role updated successfully.',
            ];
        });
    }

    /**
     * Update membership status ('active' or 'inactive').
     * Protects last active clinic manager, designated administrator, and last active user.
     */
    public function updateStatus(int $clinicId, int $targetUserId, string $newStatus, int $actorUserId, string $revision): array
    {
        if ($this->db->transDepth !== 0) {
            return $this->localizeResult(['success' => false, 'code' => 'nested_transaction_rejected']);
        }
        return $this->localizeResult($this->mutateMembershipStatus($clinicId, $targetUserId, $newStatus, $actorUserId, 'edit', $revision));
    }

    private function mutateMembershipStatus(int $clinicId, int $targetUserId, string $newStatus, int $actorUserId, string $requiredAction, string $revision): array
    {
        if (!in_array($newStatus, ['active', 'inactive'], true)) {
            return [
                'success' => false,
                'code' => 'invalid_status',
                'message' => 'Invalid status specified.',
            ];
        }

        // 1. Authorize actor
        $auth = $this->authorizeActor($clinicId, $actorUserId, $requiredAction);
        if (!$auth['authorized']) {
            return [
                'success' => false,
                'code' => $auth['code'] ?? 'unauthorized',
                'message' => $auth['message'] ?? 'Unauthorized.',
            ];
        }

        if ($actorUserId === $targetUserId && $newStatus === 'inactive') {
            return ['success' => false, 'code' => 'cannot_deactivate_self'];
        }

        // 2. Protect platform account
        if ($this->permissionService->isSuperAdmin($targetUserId)) {
            return [
                'success' => false,
                'code' => 'cannot_mutate_platform_account',
                'message' => 'Cannot modify membership of a platform super administrator account.',
            ];
        }

        return $this->runInTransaction(function (BaseConnection $db) use ($clinicId, $targetUserId, $newStatus, $actorUserId, $auth, $requiredAction, $revision) {
            $access = $this->lockMembershipContext($db, $clinicId, $actorUserId, $auth['mode'], $requiredAction);
            if (!$access['success']) {
                return $access;
            }

            if ($failure = $this->mutableTargetUnderLock($db, $targetUserId)) {
                return $failure;
            }

            // Lock membership row
            $membership = $db->query('SELECT * FROM clinic_users WHERE clinic_id = ? AND user_id = ? FOR UPDATE', [$clinicId, $targetUserId])->getRowArray();
            if (!$membership) {
                return [
                    'success' => false,
                    'code' => 'membership_not_found',
                    'message' => 'User membership not found in this clinic.',
                ];
            }

            $unchanged = ($membership['status'] ?? '') === $newStatus;
            if (($unchanged || $newStatus === 'inactive')
                && !MembershipReview::matches($db, $membership, $revision, $unchanged ? $actorUserId : null)) {
                return self::changed();
            }

            if ($unchanged) {
                return ['success' => true, 'code' => 'membership_unchanged', 'status' => $newStatus, 'message' => 'Clinic access is unchanged.'];
            }

            if ($newStatus === 'inactive') {
                // Correct column: setting_value
                $setting = $db->query(
                    'SELECT setting_value FROM settings WHERE clinic_id = ? AND setting_key = ? FOR UPDATE',
                    [$clinicId, ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN]
                )->getRowArray();

                if ($setting && (int) ($setting['setting_value'] ?? 0) === $targetUserId) {
                    return [
                        'success' => false,
                        'code' => 'cannot_deactivate_designated_admin',
                        'message' => lang('UserRole.cannotDemoteLastAdmin'),
                    ];
                }

                $currentRoleId = (int) ($membership['role_id'] ?? 0);
                if ($this->isManagerRole($currentRoleId)) {
                    $otherManagers = $this->countActiveManagers($clinicId, $targetUserId, $db);
                    if ($otherManagers <= 0) {
                        return [
                            'success' => false,
                            'code' => 'cannot_deactivate_last_admin',
                            'message' => lang('UserRole.cannotDemoteLastAdmin'),
                        ];
                    }
                }

                $activeUsersCount = $this->countActiveUsers($clinicId, $db);
                if ($activeUsersCount <= 1 && $db->table('users')->where(['id'=>$targetUserId, 'active'=>1])->countAllResults()) {
                    return [
                        'success' => false,
                        'code' => 'cannot_deactivate_last_user',
                        'message' => lang('UserRole.cannotDeactivateLastUser'),
                    ];
                }
            } else {
                // A doctor without credentials can rejoin without gaining authentication.
                $targetUser = $db->query('SELECT id, active, email FROM users WHERE id = ? FOR UPDATE', [$targetUserId])->getRowArray();
                if (!$targetUser || ($targetUser['email'] !== null && (int) ($targetUser['active'] ?? 0) !== 1
                    && (!in_array($auth['mode'], ['tenant', 'web_impersonation'], true) || !$this->canReturnWithoutLogin($clinicId, $targetUserId, true)))) {
                    return [
                        'success' => false,
                        'code' => 'global_user_inactive',
                        'message' => 'Cannot activate membership for an inactive user account.',
                    ];
                }

                $targetRole = $db->query('SELECT * FROM roles WHERE id = ? LOCK IN SHARE MODE', [(int) $membership['role_id']])->getRowArray();
                if (!$targetRole || ($targetUser['email'] === null && !ProviderDirectoryService::isDoctorRole($targetRole['slug'], (int) $targetRole['is_doctor']))
                    || (int) $targetRole['is_active'] !== 1 || $targetRole['slug'] === 'super_admin'
                    || ($targetRole['clinic_id'] !== null && (int) $targetRole['clinic_id'] !== $clinicId)) {
                    return ['success' => false, 'code' => 'invalid_role', 'message' => 'Membership role must be active and valid for this clinic.'];
                }

                if (!MembershipReview::matches($db, $membership, $revision, activationRole: $this->lockedRoleRevision($targetRole))) {
                    return self::changed();
                }

                // Check quota
                try {
                    $this->assertUserSeatAvailable($clinicId, 'user_activate');
                } catch (\Throwable $e) {
                    return [
                        'success' => false,
                        'code' => 'plan_quota_exceeded',
                        'message' => 'Plan user limit reached.',
                    ];
                }
            }

            if ($newStatus === 'inactive' && (new ClinicDutyImpact($db))->blocks($clinicId, $targetUserId)) {
                return ['success'=>false, 'code'=>'assigned_visits'];
            }

            $updated = $db->table('clinic_users')
                ->where('id', $membership['id'])
                ->update([
                    'status' => $newStatus,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

            if (!$updated) {
                return [
                    'success' => false,
                    'code' => 'update_failed',
                    'message' => 'Failed to update membership status.',
                ];
            }

            $removed = MembershipReview::clearLinks($db, (int)$membership['id']);
            $auditSuccess = $this->auditService->logEvent('clinic_member_status_update', [
                'actor_user_id' => $actorUserId,
                'route' => '/users/' . $targetUserId . '/status',
                'method' => 'POST',
                'metadata' => [
                    'target_user_id' => $targetUserId,
                    'clinic_id' => $clinicId,
                    'membership_id' => (int) $membership['id'],
                    'role_id' => (int) $membership['role_id'],
                    'previous_additional_role_ids' => $removed, 'additional_role_ids' => [],
                    'previous_revision' => $revision,
                    'new_status' => $newStatus,
                ],
            ], true);

            if (!$auditSuccess) {
                return [
                    'success' => false,
                    'code' => 'audit_failed',
                    'message' => 'Audit logging failed.',
                ];
            }

            return [
                'success' => true,
                'status' => $newStatus,
                'message' => 'Status updated successfully.',
            ];
        });
    }

    /**
     * Remove membership from clinic (sets status = 'inactive').
     * Fail closed: immediate revocation of tenant authority.
     */
    public function removeMembership(int $clinicId, int $targetUserId, int $actorUserId, string $revision): array
    {
        if ($this->db->transDepth !== 0) {
            return $this->localizeResult(['success' => false, 'code' => 'nested_transaction_rejected']);
        }
        return $this->localizeResult($this->mutateMembershipStatus($clinicId, $targetUserId, 'inactive', $actorUserId, 'delete', $revision));
    }

    /**
     * Canonical checked CP method to link/add an existing user to a clinic.
     * Restricted to Control Plane mode (global_mode=true, platform superadmin).
     */
    public function addExistingUserMembership(int $clinicId, int $targetUserId, int $roleId, int $actorUserId, string $revision, string $roleRevision): array
    {
        if ($this->db->transDepth !== 0) {
            return $this->localizeResult(['success' => false, 'code' => 'nested_transaction_rejected']);
        }
        return $this->localizeResult($this->performAddExistingUserMembership($clinicId, $targetUserId, $roleId, $actorUserId, $revision, $roleRevision));
    }

    protected function performAddExistingUserMembership(int $clinicId, int $targetUserId, int $roleId, int $actorUserId, string $revision, string $roleRevision): array
    {
        // 1. Authorize actor: must be platform superadmin in CP mode
        $auth = $this->authorizeActor($clinicId, $actorUserId, 'create');
        if (!$auth['authorized'] || ($auth['mode'] ?? '') !== 'control_plane') {
            return [
                'success' => false,
                'code' => 'cp_authority_required',
                'message' => 'Direct user linking to clinics is restricted to platform administrators.',
            ];
        }

        // 2. Validate clinic and role
        $clinic = $this->clinicModel->find($clinicId);
        if (!$clinic || ($clinic['status'] ?? '') !== 'active') {
            return [
                'success' => false,
                'code' => 'invalid_clinic',
                'message' => 'Invalid clinic selected.',
            ];
        }

        $role = $this->roleModel->findAssignableRoleById($roleId, $clinicId, true);
        if (!$role || ($role['slug'] ?? '') === 'super_admin') {
            return [
                'success' => false,
                'code' => 'invalid_role',
                'message' => 'Invalid role selected for this clinic.',
            ];
        }

        return $this->runInTransaction(function (BaseConnection $db) use ($clinicId, $targetUserId, $roleId, $actorUserId, $auth, $revision, $roleRevision) {
            $access = $this->lockMembershipContext($db, $clinicId, $actorUserId, $auth['mode'], 'create', 'Platform administrator authority revoked.');
            if (!$access['success']) {
                return $access;
            }

            if ($failure = $this->mutableTargetUnderLock($db, $targetUserId)) {
                return $failure;
            }

            // Lock target user
            $targetUser = $db->query('SELECT id, active FROM users WHERE id = ? FOR UPDATE', [$targetUserId])->getRowArray();
            if (!$targetUser || (int) ($targetUser['active'] ?? 0) !== 1) {
                return [
                    'success' => false,
                    'code' => 'target_user_inactive',
                    'message' => 'Target user does not exist or is inactive.',
                ];
            }

            // Lock role
            $lockedRole = $db->query('SELECT * FROM roles WHERE id = ? LOCK IN SHARE MODE', [$roleId])->getRowArray();
            if (!$lockedRole || (int) ($lockedRole['is_active'] ?? 0) !== 1 || ($lockedRole['slug'] ?? '') === 'super_admin'
                || ($lockedRole['clinic_id'] !== null && (int) $lockedRole['clinic_id'] !== $clinicId)) {
                return [
                    'success' => false,
                    'code' => 'invalid_role',
                    'message' => 'Role is not assignable or inactive.',
                ];
            }

            // Check quota under lock using canonical users_max
            try {
                $this->assertUserSeatAvailable($clinicId, 'user_add_membership');
            } catch (\Throwable $e) {
                return [
                    'success' => false,
                    'code' => 'plan_quota_exceeded',
                    'message' => 'Clinic user quota reached.',
                ];
            }

            // Check existing membership under lock
            $existing = $db->query('SELECT id, clinic_id, user_id, status, role_id, updated_at FROM clinic_users WHERE clinic_id = ? AND user_id = ? FOR UPDATE', [$clinicId, $targetUserId])->getRowArray();
            if ($existing && ($existing['status'] ?? '') === 'active') {
                return [
                    'success' => false,
                    'code' => 'already_active_member',
                    'message' => 'User is already an active member of this clinic.',
                ];
            }

            $reviewed = $existing
                ? MembershipReview::matches($db, $existing, $revision)
                : RecordRevision::matches($revision, MembershipReview::absent($clinicId, $targetUserId));
            if (!$reviewed || !RecordRevision::matches($roleRevision, $this->lockedRoleRevision($lockedRole))) {
                return self::changed();
            }

            if ($existing) {
                $saved = $db->table('clinic_users')->where('id', $existing['id'])->update([
                    'role_id' => $roleId,
                    'status' => 'active',
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
                $action = 'membership_reactivate';
            } else {
                $saved = $db->table('clinic_users')->insert([
                    'clinic_id' => $clinicId,
                    'user_id' => $targetUserId,
                    'role_id' => $roleId,
                    'status' => 'active',
                    'created_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
                $action = 'membership_add';
            }

            if (!$saved) {
                return [
                    'success' => false,
                    'code' => 'save_failed',
                    'message' => 'Failed to save membership.',
                ];
            }

            $removed = $existing ? MembershipReview::clearLinks($db, (int)$existing['id']) : [];
            $auditSuccess = $this->auditService->logEvent($action, [
                'actor_user_id' => $actorUserId,
                'route' => '/controlplane/users/' . $targetUserId . '/memberships/add',
                'method' => 'POST',
                'metadata' => [
                    'target_user_id' => $targetUserId,
                    'clinic_id' => $clinicId,
                    'role_id' => $roleId,
                    'role_slug' => $lockedRole['slug'] ?? null,
                    'previous_additional_role_ids' => $removed, 'additional_role_ids' => [],
                ],
            ], true);

            if (!$auditSuccess) {
                return [
                    'success' => false,
                    'code' => 'audit_failed',
                    'message' => 'Audit logging failed for membership addition.',
                ];
            }

            return [
                'success' => true,
                'message' => 'Membership saved successfully.',
            ];
        });
    }
}
