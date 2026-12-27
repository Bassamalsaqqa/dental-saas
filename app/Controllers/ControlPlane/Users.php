<?php

namespace App\Controllers\ControlPlane;

use App\Controllers\BaseController;
use App\Models\UserModel;
use App\Models\RoleModel;
use App\Models\ClinicUserModel;
use App\Models\ClinicModel;
use App\Services\ControlPlaneAuditService;
use App\Services\ClinicAdminLifecycleService;
use App\Services\MembershipReview;
use App\Services\ClinicMembershipService;
use App\Libraries\IonAuth;
use App\Libraries\PersonNameSearch;
use App\Libraries\RecordChanged;
use App\Services\PlatformAccountActions;
use App\Services\PlatformAccountResult;
use App\Services\PlatformDirectory;

class Users extends BaseController
{
    protected $auditService;
    protected $ionAuth;
    protected $roleModel;

    public function __construct()
    {
        $this->auditService = new ControlPlaneAuditService();
        $this->ionAuth = new IonAuth();
        $this->roleModel = new RoleModel();
    }

    /**
     * Control-plane queries on clinic_users must not require tenant session context.
     */
    private function clinicUserModel(): ClinicUserModel
    {
        return (new ClinicUserModel())->withoutTenantScope();
    }

    /**
     * GET/POST /controlplane/users
     */
    public function index()
    {
        $this->auditService->logEvent('surface_get', [
            'route' => '/controlplane/users',
        ]);

        $request = service('request');
        $isPost = strtoupper($this->request->getMethod()) === 'POST';
        $statusFilter = strtolower(trim((string) ($request ? ($isPost ? $request->getPost('status') : $request->getGet('status')) : '')));
        $search = trim((string) ($request ? ($isPost ? $request->getPost('q') : $request->getGet('q')) : ''));

        if ($isPost) {
            $this->auditService->logEvent('surface_get', [
                'route' => '/controlplane/users',
                'method' => 'POST',
            ]);

            $draw = (int) ($request ? $request->getPost('draw') : 0);
            $start = max(0, (int) ($request ? $request->getPost('start') : 0));
            $length = max(1, min(200, (int) ($request?->getPost('length') ?? 100)));

            $orderPayload = $request ? $request->getPost('order') : null;
            $columnsPayload = $request ? $request->getPost('columns') : null;
            $orderIndex = (int) ($orderPayload[0]['column'] ?? 0);
            $orderDir = strtolower((string) ($orderPayload[0]['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
            $orderColumn = is_array($columnsPayload) && isset($columnsPayload[$orderIndex]['data'])
                ? (string) $columnsPayload[$orderIndex]['data']
                : 'email'; // Default sort

            $userModel = new UserModel();
            $recordsTotal = $userModel->countAllResults();
            $page = new PlatformDirectory($orderColumn, $orderDir, $start, $length);
            $pageRows = $this->buildUserRows($statusFilter, $search, $page);

            return $this->response->setJSON([
                'draw' => $draw,
                'recordsTotal' => $recordsTotal,
                'recordsFiltered' => $page->filtered,
                'data' => (new PlatformAccountActions($this->ionAuth, $this->auditService))->directory($pageRows),
                'csrf_token' => csrf_hash(),
            ]);
        }

        $userModel = new UserModel();
        $totalUsers = $userModel->countAllResults();
        $activeUsers = $userModel->where('active', 1)->countAllResults();
        $newUsers = $userModel->where('created_on >=', strtotime('first day of this month'))->countAllResults();

        return view('control_plane/users/index', [
            'title' => lang('UI.cpUsers'),
            'platformOutcome' => PlatformAccountResult::take('controlplane/users', $this->request->getGet('result')),
            'stats' => [
                'total' => $totalUsers,
                'active' => $activeUsers,
                'new' => $newUsers,
            ],
            'filters' => [
                'status' => $statusFilter,
                'q' => $search,
            ],
        ]);
    }

    private function buildUserRows(string $statusFilter, string $search, ?PlatformDirectory $page = null): array
    {
        $page ??= new PlatformDirectory('', 'desc', 0, 100);
        $builder = (new UserModel())->builder();

        if ($statusFilter === 'active') {
            $builder->where('active', 1);
        } elseif ($statusFilter === 'inactive') {
            $builder->where('active', 0);
        }

        $search = PersonNameSearch::normalize($search);
        if ($search !== '') {
            $literal = PersonNameSearch::literal($builder, $search);
            $builder->groupStart()
                ->like('email', $literal);
            PersonNameSearch::orWhereFullName($builder, 'first_name', 'last_name', $search);
            $builder->groupEnd();
        }

        $users = $page->users($builder);
        if (!$users) return [];
        $userIds = array_column($users, 'id');
        $clinicNames = PlatformDirectory::memberships($userIds);
        $roles = PlatformDirectory::roles($userIds, array_filter($clinicNames));
        $rows = [];
        foreach ($users as $user) {
            $clinicList = $clinicNames[$user['id']];
            $rows[] = [
                'id' => $user['id'],
                'avatar' => ui_initials($user['first_name'] ?? '', $user['last_name'] ?? '', 'U'),
                'name' => trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')),
                'email' => $user['email'],
                'role' => $roles[$user['id']],
                'clinic_count' => count($clinicList),
                'clinic_names' => $clinicList,
                'status' => $user['active'] == 1 ? 'active' : 'inactive',
                'created_on' => date('Y-m-d', $user['created_on']),
            ];
        }

        return $rows;
    }

    /**
     * GET /controlplane/users/{id}
     */
    public function show(int $id)
    {
        $this->auditService->logEvent('surface_get', [
            'route' => '/controlplane/users/' . $id,
        ]);

        $userModel = new UserModel();
        $user = $userModel->find($id);
        
        if (!$user) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('User not found');
        }

        $assignments = $this->clinicUserModel()->where('user_id', $id)->findAll();
        $events = MembershipReview::latest(array_column($assignments, 'id'));
        $links = MembershipReview::links(array_column($assignments, 'id'));
        $byClinic = array_column($assignments, null, 'clinic_id');
        // The directory counts active links, including those at unavailable clinics.
        $active = array_filter($assignments, static fn($row) => $row['status'] === 'active');
        $query = (new ClinicModel())->select('id, name, slug, status')->where('status', 'active');
        if ($active) $query->orWhereIn('id', array_column($active, 'clinic_id'));
        $clinics = $unavailableClinics = [];
        foreach ($query->orderBy('name')->orderBy('id')->findAll() as $clinic) {
            if ($clinic['status'] === 'active') {
                $clinics[] = $clinic;
            } else {
                $unavailableClinics[] = $clinic;
            }
        }
        $clinicIds = array_column($clinics, 'id');
        $roleDirectory = $this->roleModel->platformMembershipRoles($clinicIds, array_column($active, 'clinic_id'));
        $choices = [];
        $roleReviews = MembershipReview::roles(array_filter($roleDirectory['roles'],
            static fn($role) => (int) $role['is_active'] === 1 && $role['slug'] !== 'super_admin'), choices: $choices);
        $eligible = array_filter($choices, static fn($role) => $role['extra']);
        $memberships = $assignableClinics = [];
        foreach ($clinics as $clinic) {
            $clinicId = (int) $clinic['id'];
            $membership = $byClinic[$clinicId] ?? null;
            $revision = $membership
                ? MembershipReview::of($membership, $events[$membership['id']] ?? 0, $links[$membership['id']] ?? [])
                : MembershipReview::absent($clinicId, $id);
            if (($membership['status'] ?? '') !== 'active') {
                $assignableClinics[] = $clinic + ['revision' => $revision, 'returning' => (bool) $membership];
                continue;
            }
            $assigned = $links[$membership['id']] ?? [];
            $names = array_column($roleDirectory['choices'][$clinicId] ?? [], 'name', 'id');
            $extras = array_intersect_key($names, $assigned, $eligible);
            unset($extras[$membership['role_id']]);
            $memberships[] = $membership + [
                'extraNames' => $extras, 'hiddenExtras' => count($assigned) > count($extras),
                'revision' => $revision, 'clinic_name' => $clinic['name'], 'clinic_slug' => $clinic['slug'],
            ];
        }

        $clinicAdminService = new ClinicAdminLifecycleService();
        $userClinicIds = array_map(static fn($m) => (int) ($m['clinic_id'] ?? 0), $memberships);
        $designatedIds = (new \App\Models\SettingsModel())->withoutTenantScope()
            ->where('setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)
            ->where('setting_value', (string) $id)->findColumn('clinic_id') ?? [];
        $clinicStatuses = array_column($clinics, 'status', 'id');
        $clinicAdmins = $clinicAdminService->getClinicAdministrators(
            array_merge($userClinicIds, array_intersect($designatedIds, $clinicIds))
        );
        $adminCandidates = [];
        foreach ($clinicAdmins as $clinicId => $info) {
            if (!empty($info['account_missing'])) continue;
            $clinicAdmins[$clinicId]['clinic_status'] = $clinicStatuses[$clinicId];
            $adminCandidates[$clinicId][$id] = $byClinic[$clinicId] ?? null;
        }
        $adminReviews = $clinicAdminService->administratorReviews($clinicAdmins, $adminCandidates, [$id => $user]);
        // Degraded designations allow repair only. They are not active memberships.
        $restoreClinics = [];
        foreach ($clinics as $clinic) {
            $clinicId = (int) $clinic['id'];
            $info = $clinicAdmins[$clinicId] ?? [];
            if ((int) $user['active'] === 1 && !in_array($clinicId, $userClinicIds, true)
                && ($info['designation_source'] ?? '') === 'designated'
                && (int) ($info['admin_user']['id'] ?? 0) === $id
                && $info['state'] === ClinicAdminLifecycleService::STATE_INACTIVE_MEMBERSHIP) {
                $restoreClinics[$clinicId] = [
                    'name' => $clinic['name'],
                    'issue_codes' => $info['issue_codes'],
                ];
            }
        }

        // Attach role labels and administrator status for membership table.
        foreach ($memberships as &$membership) {
            $clinicId = (int) ($membership['clinic_id'] ?? 0);
            $currentRole = $roleDirectory['roles'][(int) $membership['role_id']] ?? null;
            if (isset($currentRole['clinic_id']) && (int) $currentRole['clinic_id'] !== $clinicId) $currentRole = null;
            $membership['effectiveExtras'] = isset($choices[$membership['role_id']]) && $currentRole
                ? $membership['extraNames'] : [];
            $membership['role_name'] = $currentRole
                ? $roleDirectory['labels']->name($currentRole, $clinicId)
                : lang('ActivityLog.notAvailable');
            $membership['role_slug'] = $currentRole['slug'] ?? null;

            $adminInfo = $clinicAdmins[$clinicId] ?? null;
            $isDesignatedAdmin = $adminInfo && ($adminInfo['designation_source'] ?? '') === 'designated' && (int) ($adminInfo['admin_user']['id'] ?? 0) === $id;
            $isFallbackCandidate = $adminInfo && in_array(($adminInfo['designation_source'] ?? ''), ['fallback', 'oldest_manager'], true) && (int) ($adminInfo['admin_user']['id'] ?? 0) === $id;

            $membership['admin_info'] = $adminInfo;
            $membership['is_designated_admin'] = $isDesignatedAdmin;
            $membership['is_fallback_candidate'] = $isFallbackCandidate;
            $membership['admin_state'] = $adminInfo['state'] ?? 'unassigned';
            $membership['admin_is_healthy'] = (bool) ($adminInfo['is_healthy'] ?? false);
        }
        unset($membership);

        return view('control_plane/users/show', [
            'title' => lang('Studio.platformAccountIdentity'),
            'accountReviews' => (new PlatformAccountActions($this->ionAuth, $this->auditService))->profile($user),
            'userProfile' => array_intersect_key($user, array_flip(['id','first_name','last_name','email','phone','active','created_on'])),
            'memberships' => $memberships,
            'unavailableClinics' => $unavailableClinics,
            'roleReviews' => $roleReviews,
            'restoreClinics' => $restoreClinics,
            'adminReviews' => $adminReviews,
            'platformOutcome' => PlatformAccountResult::take("controlplane/users/$id", $this->request->getGet('result')),
            'clinics' => $clinics,
            'assignableClinics' => $assignableClinics,
            'rolesByClinic' => $roleDirectory['choices'],
            'assignableRoles' => $roleDirectory['assignable'],
        ]);
    }

    /**
     * POST /controlplane/users/{id}/admin/designate
     * Designates this user as primary administrator for a clinic where they are already a member.
     */
    public function designateClinicAdmin(int $id)
    {
        return $this->changeClinicAdministrator($id, false);
    }

    public function restoreClinicAdmin(int $id)
    {
        return $this->changeClinicAdministrator($id, true);
    }

    private function changeClinicAdministrator(int $id, bool $restore)
    {
        $clinicId = $this->parsePositiveInt($this->request->getPost('clinic_id')) ?? 0;
        $finish = static fn($outcome) => PlatformAccountResult::administratorChange(
            "controlplane/users/$id", $clinicId, $id, $outcome
        );
        $user = (new UserModel())->find($id);
        if (!$user) return $finish('UI.userNotFound');
        if ((int) $user['active'] !== 1) return $finish('UI.clinicAdminAccountDeactivatedHelp');
        if (!$clinicId) return $finish('UI.clinicAdminSelectClinic');
        $operator = (int) session('user_id');
        if (!$operator) return $finish('UI.operatorIdentityRequired');

        $reason = $this->request->getPost('reason');
        $reason = is_string($reason) ? trim($reason) : '';
        $revision = $this->reviewedRecordRevision();
        $service = new ClinicAdminLifecycleService();
        if ($restore) {
            $expected = $this->parsePositiveInt($this->request->getPost('expected_designated_admin_id'));
            if (!$expected) return $finish('UI.clinicAdminErrorExpectedAdminRequired');
            if ($expected !== $id) return $finish('UI.clinicAdminErrorTargetMismatch');
            $result = $service->restoreAdministrator($clinicId, $id, $operator,
                $reason !== '' ? $reason : 'Restored via user profile UI', $expected, fromUserProfile: true, revision: $revision);
            if (in_array($result['code'], ['subscription_inactive', 'plan_quota_exceeded'], true)) {
                throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
            }
            return $finish($result);
        }

        if (!(new ClinicModel())->find($clinicId)) return $finish('UI.clinicNotFound');
        if (!$this->clinicUserModel()->where(['clinic_id'=>$clinicId, 'user_id'=>$id])->first()) {
            return $finish('UI.clinicAdminCrossClinicForbidden');
        }
        $reason = $reason !== '' ? $reason : 'Designated via user profile UI';
        // A reviewed transfer cannot become an assignment if the incumbent disappears.
        $raw = $this->request->getPost('expected_admin_id');
        if ($raw !== null && $raw !== '') {
            $expected = $this->parsePositiveInt($raw);
            if (!$expected) return $finish('UI.clinicAdminErrorExpectedAdminRequired');
            $choice = $this->request->getPost('previous_admin_action');
            if (!in_array($choice, ['demote_to_staff', 'keep_role', 'deactivate_membership'], true)) {
                return $finish('UI.clinicAdminErrorInvalidPreviousAdminAction');
            }
            return $finish($service->replaceAdministrator($clinicId, $id, $operator, $choice, $reason, $expected,
                fromUserProfile: true, revision: $revision));
        }

        $current = $service->getClinicAdministrator($clinicId);
        if ($current['has_admin']) {
            if ((int) $current['admin_user']['id'] !== $id) return $finish('UI.clinicAdminErrorExpectedAdminRequired');
            if ($current['is_designated']) {
                return $finish($current['is_healthy'] ? 'UI.userAlreadyPrimaryAdmin' : 'UI.clinicAdminAlreadyDesignatedDegraded');
            }
        }
        return $finish($service->assignAdministrator($clinicId, $id, $operator, $reason,
            fromUserProfile: true, revision: $revision));
    }

    private function parsePositiveInt(mixed $value): ?int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]*$/D', (string) $value)) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? null : $id;
    }

    /**
     * POST /controlplane/users/{id}/memberships/add
     */
    public function addMembership(int $id)
    {
        if (!(new UserModel())->find($id)) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $clinicId = $this->parsePositiveInt($this->request->getPost('clinic_id'));
        $roleId = $this->parsePositiveInt($this->request->getPost('role_id'));
        if ($clinicId === null || $roleId === null) {
            return PlatformAccountResult::redirect("controlplane/users/$id", false, 'UserRole.membershipClinicRoleRequired');
        }

        $result = (new ClinicMembershipService())->addExistingUserMembership(
            $clinicId, $id, $roleId, (int) $this->ionAuth->getUserId(), $this->reviewedRecordRevision(),
            MembershipReview::selected($this->request->getPost('role_reviews'), $roleId)
        );
        return PlatformAccountResult::membershipChange($id, $clinicId, $result);
    }

    public function updateMembershipRole(int $id, int $membershipId)
    {
        $membership = $this->clinicUserModel()->find($membershipId);
        if (!$membership || (int) $membership['user_id'] !== $id) {
            return PlatformAccountResult::redirect("controlplane/users/$id", false, 'UserRole.membershipOperationDenied');
        }
        $roleId = $this->parsePositiveInt($this->request->getPost('role_id'));
        if ($roleId === null) {
            return PlatformAccountResult::redirect("controlplane/users/$id", false, 'UserRole.membershipInvalidRole');
        }

        $clinicId = (int) $membership['clinic_id'];
        $intent = $this->request->getPost('extra_intent');
        if (!in_array($intent, [null, 'keep', 'clear'], true)) {
            return PlatformAccountResult::redirect("controlplane/users/$id", false, 'UserRole.membershipOperationDenied');
        }
        $result = (new ClinicMembershipService())->replaceRole(
            $clinicId, $id, $roleId, (int) $this->ionAuth->getUserId(), $this->reviewedRecordRevision(),
            MembershipReview::selected($this->request->getPost('role_reviews'), $roleId),
            $intent === 'clear' ? [] : null, keepExtras: $intent === 'keep'
        );
        return PlatformAccountResult::membershipChange($id, $clinicId, $result);
    }

    public function removeMembership(int $id, int $membershipId)
    {
        $membership = $this->clinicUserModel()->find($membershipId);
        if (!$membership || (int) $membership['user_id'] !== $id) {
            return PlatformAccountResult::redirect("controlplane/users/$id", false, 'UserRole.membershipOperationDenied');
        }
        $clinicId = (int) $membership['clinic_id'];
        $result = (new ClinicMembershipService())->removeMembership(
            $clinicId, $id, (int) $this->ionAuth->getUserId(), $this->reviewedRecordRevision()
        );
        return PlatformAccountResult::membershipChange($id, $clinicId, $result);
    }

    /**
     * POST /controlplane/users/{id}/reset-password
     */
    public function resetPassword(int $id)
    {
        $password = $this->request->getPost('password');
        if (!is_string($password) || strlen($password) < 8) {
            return $this->accountResult($id, false, 'Studio.pcPasswordLength');
        }
        return $this->changeAccount($id, $password);
    }

    /**
     * POST /controlplane/users/{id}/toggle-status
     */
    public function toggleStatus(int $id)
    {
        if ($id === (int) session('user_id')) {
            return $this->accountResult($id, false, 'Studio.platformSelfDisable');
        }
        return $this->changeAccount($id);
    }

    private function changeAccount(int $id, ?string $password = null)
    {
        try {
            $actions = new PlatformAccountActions($this->ionAuth, $this->auditService);
            $saved = $actions->apply($id, $this->request->getPost('account_review'), $password,
                $this->request->getPost('expected_active'));
        } catch (RecordChanged $error) {
            return $this->accountResult($id, false, 'PlatformAccount.review', 409);
        }
        if (!$saved) {
            return $this->accountResult($id, false, $password === null ? 'Studio.platformLoginFailed' : 'Studio.pcPasswordFailed');
        }
        if ($password !== null) {
            return $this->accountResult($id, true, 'Studio.pcPasswordDone', args: [$saved['email']]);
        }
        return $this->accountResult($id, true, $saved['active'] ? 'Studio.platformAccountEnabled' : 'Studio.platformAccountDisabled');
    }

    private function accountResult(int $id, bool $success, string $label, int $status = 200, array $args = [])
    {
        $path = "controlplane/users/$id";
        if ($this->request->isAJAX()) {
            $data = ['success'=>$success, 'message'=>lang($label, $args), 'csrf_token'=>csrf_hash()];
            if ($success) $data['result'] = PlatformAccountResult::issue($path, true, $label, $args);
            return $this->response->setStatusCode($status)->setJSON($data);
        }
        return PlatformAccountResult::redirect($path, $success, $label, $args);
    }

    /**
     * POST /controlplane/users/{id}/delete
     */
    public function delete(int $id)
    {
        $userModel = new UserModel();
        $user = $userModel->find($id);
        if (!$user) {
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => false, 'message' => 'User not found.']);
            }
            return PlatformAccountResult::redirect('controlplane/users', false, 'UI.userNotFound');
        }

        // Prevent deleting self
        if ($id == session()->get('user_id')) {
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => false, 'message' => 'Cannot delete your own account.']);
            }
            return $this->accountResult($id, false, 'PlatformAccount.deleteSelf');
        }

        // Prevent deleting Super Admin (ID 1)
        if ($id == 1) {
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => false, 'message' => 'Cannot delete the primary Super Admin.']);
            }
            return $this->accountResult($id, false, 'PlatformAccount.deletePrimary');
        }

        // Preserve durable attribution even where production has no enforcing FKs.
        // Physical account purge requires a separate reviewed retention contract.
        if ($this->request->isAJAX()) {
            return $this->response->setStatusCode(409)->setJSON(['success' => false, 'message' => lang('IonAuth.delete_history_protected')]);
        }
        return $this->accountResult($id, false, 'IonAuth.delete_history_protected');
    }
}
