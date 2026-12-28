<?php

namespace App\Controllers;

use App\Config\Permissions;
use App\Libraries\DirectoryReturn;
use App\Libraries\FormRetry;
use App\Libraries\PlatformFormResult;
use App\Libraries\RecordChanged;
use App\Libraries\RecordRevision;
use App\Models\RoleModel;
use App\Models\PermissionModel;
use App\Services\PermissionService;
use App\Libraries\IonAuth;

class RoleController extends BaseController
{
    protected $roleModel;
    protected $permissionModel;
    protected $permissionService;
    protected $ionAuth;

    public function __construct()
    {
        $this->roleModel = new RoleModel();
        $this->permissionModel = new PermissionModel();
        $this->permissionService = new PermissionService();
        $this->ionAuth = new IonAuth();
    }

    /**
     * Confirm the current workspace independently of each route's action filter.
     */
    private function canManageRoles()
    {
        try {
            // Check if user is logged in first
            if (!$this->isLoggedIn()) {
                return false;
            }

            $user = $this->getCurrentUser();
            if (!$user) {
                return false;
            }

            if (session()->get('global_mode') === true) {
                return !session()->get('active_clinic_id') && $this->permissionService->isSuperAdmin($user->id);
            }
            if ((int) session()->get('active_clinic_id') <= 0) {
                return false;
            }
            return $this->permissionService->canManageRoles($user->id);
        } catch (\Throwable $e) {
            log_message('error', 'ROLE_MANAGEMENT_CHECK_FAILED');
            return false;
        }
    }

    /**
     * Ensure the request is coming from the Control Plane (Super Admin)
     */
    private function ensureControlPlane()
    {
        $session = session();
        $isSuperAdmin = false;

        try {
            $user = $this->getCurrentUser();
            if ($user) {
                $isSuperAdmin = $this->permissionService->isSuperAdmin($user->id);
            }
        } catch (\Throwable $e) {
            log_message('error', 'ROLE_CONTROL_PLANE_CHECK_FAILED');
            $isSuperAdmin = false;
        }

        if (!$isSuperAdmin || $session->get('global_mode') !== true) {
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => lang('UserRole.roleDenied')
                ]);
            }
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        return null;
    }

    protected function getRolesRoute()
    {
        return session()->get('global_mode') === true ? 'controlplane/roles' : 'roles';
    }

    /** Create and edit can be authorized without access to the directory. */
    private function directoryTarget(bool $posted = false): string
    {
        if (session()->get('global_mode') !== true
            && (!$this->hasPermission('users', 'view') || !$this->hasPermission('users', 'roles'))) {
            return 'profile';
        }
        $route = $this->getRolesRoute();
        $target = $posted ? $this->request->getPost('return_to') : $this->request->getGet('return_to');
        return is_string($target) ? (DirectoryReturn::normalize($target, [$route]) ?? $route) : $route;
    }

    private function roleRestriction(?array $role): ?string
    {
        if (!$role) return 'UserRole.roleUnavailable';
        if (session()->get('global_mode') === true) {
            if ($role['clinic_id'] !== null) return 'UserRole.roleDenied';
        } else {
            if ($role['clinic_id'] === null) return 'UserRole.roleProtected';
            if ((int) $role['clinic_id'] !== (int) session()->get('active_clinic_id')) return 'UserRole.roleDenied';
        }
        return $role['slug'] === 'super_admin' ? 'UserRole.roleProtected' : null;
    }

    /**
     * Display roles list (System + Clinic Roles)
     */
    public function index()
    {
        // Check if user can manage roles
        if (!$this->canManageRoles()) {
            return redirect()->to('/dashboard')->with('error', lang('UserRole.roleDenied'));
        }

        $clinicId = session()->get('active_clinic_id');
        $globalMode = session()->get('global_mode') === true;

        $query = $this->request->getGet();
        $filters = [
            'search' => is_string($query['search'] ?? null) ? trim($query['search']) : '',
            'status' => in_array($query['status'] ?? '', ['active', 'inactive'], true) ? $query['status'] : '',
        ];
        $page = filter_var($query['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1;
        $directory = $this->roleModel->directory($globalMode ? null : (int) $clinicId, $globalMode, $filters, $page);
        $data = [
            'title' => lang('UI.menuRoleManagement'),
            'roles' => $directory['rows'],
            'roleLabels' => $this->roleModel->pageLabels($directory['rows'], $globalMode ? null : (int) $clinicId),
            'filters' => $filters,
            'page' => $directory['page'],
            'pages' => $directory['pages'],
            'total' => $directory['total'],
            'record' => filter_var($query['record'] ?? 0, FILTER_VALIDATE_INT) ?: 0,
            'permissions' => $this->hasPermission('users', 'create') ? $this->permissionModel->getGroupedByModule() : [],
            'global_mode' => $globalMode,
            'rolesRoute' => $this->getRolesRoute(),
        ];

        return $this->rolePage('index', $data);
    }

    /**
     * Show role creation form
     */
    public function create()
    {
        // Permission check
        if (!$this->canManageRoles()) {
            return redirect()->to('/dashboard')->with('error', lang('UserRole.roleDenied'));
        }

        $data = [
            'title' => lang('UserRole.createNewRoleTitle'),
            'permissions' => $this->permissionModel->getGroupedByModule(),
            'return_to' => $this->directoryTarget(),
        ];
        $data['rolesRoute'] = $this->getRolesRoute();

        return $this->rolePage('create', $data);
    }

    /**
     * Store new role
     */
    public function store()
    {
        if (!$this->canManageRoles()) {
            return redirect()->to('/dashboard')->with('error', lang('UserRole.roleDenied'));
        }

        return $this->saveRole(null);
    }

    /**
     * Show role edit form
     */
    public function edit($id)
    {
        if (!$this->canManageRoles()) {
            return redirect()->to('/dashboard')->with('error', lang('UserRole.roleDenied'));
        }

        $role = $this->roleModel->find($id);
        if ($reason = $this->roleRestriction($role)) {
            return redirect()->to(base_url($this->directoryTarget()))->with('error', lang($reason));
        }

        $decisions = $this->roleModel->decisions((int) $id);
        $roleLabel = $this->roleModel->pageLabels([$role], $role['clinic_id'])->name($role);
        $data = [
            'record_revision' => RoleModel::revision($role, $decisions),
            'title' => lang('Studio.editRole') . ' · ' . $roleLabel,
            'roleLabel' => $roleLabel,
            'role' => $role,
            'permissions' => $this->permissionModel->getGroupedByModule(),
            'role_permissions' => array_keys(array_filter($decisions, static fn($grant) => $grant === 1)),
            'return_to' => $this->directoryTarget(),
        ];
        $data['rolesRoute'] = $this->getRolesRoute();

        if ($data['rolesRoute'] === 'roles') {
            $data['assignmentCount'] = $this->roleModel->clinicAssignmentCount($role, (int) session('active_clinic_id'));
        }
        return $this->rolePage('edit', $data);
    }

    /**
     * Update role
     */
    public function update($id)
    {
        if (!$this->canManageRoles()) {
            return redirect()->to('/dashboard')->with('error', lang('UserRole.roleDenied'));
        }

        $role = $this->roleModel->find($id);
        if ($reason = $this->roleRestriction($role)) {
            return redirect()->to(base_url($this->directoryTarget(true)))->with('error', lang($reason));
        }

        return $this->saveRole($role);
    }

    private function retryStore(): string
    {
        return session()->get('global_mode') === true ? PlatformFormResult::class : FormRetry::class;
    }

    /** A rejected submission belongs to exactly one workspace, actor, form and record. */
    private function rolePage(string $page, array $data): string
    {
        $path = $data['rolesRoute'] . match ($page) {
            'edit' => '/'.(int) $data['role']['id'].'/edit',
            'create' => '/create',
            default => '',
        };
        $retry = $this->retryStore()::take(session(), $path, $this->request->getGet('retry'),
            review: static function (array $result) use ($page, $data): array {
                // Never give an earlier selection the revision of the latest grants.
                if ($page === 'edit' && !RecordRevision::matches($result['record_revision'] ?? null, $data['record_revision'])) {
                    $result['draft'] = [];
                    $result['errors'] = [];
                    $result['error'] = 'roleReviewChanges';
                }
                return $result;
            });

        if ($retry) {
            $data['languageRetry'] = $retry['languageRetry'];
            if ($page !== 'index' && $data['return_to'] !== 'profile') {
                $data['return_to'] = $retry['return_to'];
            }
            foreach ($retry['errors'] as $field => $label) $retry['errors'][$field] = lang('UserRole.'.$label);
            if (isset($retry['error'])) $retry['error'] = lang('UserRole.'.$retry['error']);
        }
        return FormRetry::render(session(), $retry, fn() => $this->view('roles/'.$page, $data));
    }

    private function saveRole(?array $role)
    {
        $id = $role['id'] ?? null;
        $route = $this->getRolesRoute();
        $clinicId = $id ? $role['clinic_id'] : (session()->get('global_mode') === true ? null : session()->get('active_clinic_id'));
        $input = $this->request->getPost();
        $revision = $id ? $this->reviewedRecordRevision() : '';
        foreach (['name', 'slug'] as $field) {
            if (is_string($input[$field] ?? null)) $input[$field] = trim($input[$field]);
        }
        $fields = ['name'=>'roleNameInvalid', 'slug'=>'roleSlugInvalid', 'description'=>'roleDescriptionInvalid',
            'is_medical'=>'roleMedicalInvalid', 'is_active'=>'roleStatusInvalid'];
        $clinicCreate = !$id && $clinicId && $route === 'roles';
        $automaticCode = $clinicCreate && ($input['slug'] ?? '') === '';
        if ($automaticCode) $input['slug'] = 'team_' . bin2hex(random_bytes(6));
        if ($clinicCreate || ($clinicId && $route === 'roles' && empty($role['is_doctor']) && empty($role['is_system']))) {
            $fields['is_doctor'] = 'roleMedicalInvalid';
        }
        $draft = array_filter(array_intersect_key($input, $fields), 'is_scalar');
        $permissions = $input['permissions'] ?? [];
        $draft['permissions'] = is_array($permissions) ? array_values(array_filter($permissions, static fn($permission) =>
            (is_string($permission) || is_int($permission)) && ctype_digit((string) $permission) && (int) $permission > 0
        )) : [];

        $errors = [];
        if (!$this->validateData($input, [
            'name' => 'required|string|max_length[100]', 'slug' => 'required|string|max_length[100]',
            'description' => 'permit_empty|string', 'is_medical' => 'permit_empty|in_list[0,1]',
            'is_active' => 'permit_empty|in_list[0,1]',
            'is_doctor' => 'permit_empty|in_list[0,1]',
        ])) {
            $errors = array_intersect_key($fields, $this->validator->getErrors());
        }
        if (!is_array($permissions) || count($permissions) !== count($draft['permissions'])) {
            $errors['role-categories'] = 'roleGrantsInvalid';
        }
        if (!empty($role['is_doctor']) || !empty($draft['is_doctor'])) {
            $draft['is_medical'] = '1';
        }
        $errors += $this->roleModel->identityErrors(array_diff_key($draft, $errors), $clinicId, $id);
        if (!$errors) {
            $values = array_intersect_key($draft, $fields) + ['description'=>null, 'is_medical'=>0, 'is_active'=>1];
            try {
                $saved = $id
                    ? $this->roleModel->updateWithPermissions($id, $values, $draft['permissions'], $role, $revision, $restricted, $roster)
                    : $this->roleModel->createWithPermissions($values + [
                        'is_system'=>0, 'clinic_id'=>$clinicId, 'created_by'=>$this->getCurrentUser()->id,
                    ], $draft['permissions']);
            } catch (RecordChanged) {
                $saved = false;
                $revision = '';
            } catch (\CodeIgniter\Database\Exceptions\DatabaseException $error) {
                // A competing insert or an older global name constraint can still reject the write.
                if ((int) $error->getCode() !== 1062) throw $error;
                $saved = false;
                $errors = $this->roleModel->identityErrors($draft, $clinicId, $id);
            }
            if (!empty($roster)) {
                $errors['is_active'] = 'rosterRestricted';
            }
            if (!empty($restricted)) {
                $errors['role-categories'] = 'additionalRestricted';
            }
            if ($saved) {
                // Re-evaluate access after a role change, including edits to the current operator's own role.
                return $this->redirectAfterWorkflow($this->directoryTarget(true), readPostedReturnTo: false)
                    ->with('success', lang($id ? 'Studio.noticeRoleUpdated' : 'Studio.noticeRoleCreated'));
            }
        }

        if ($automaticCode) unset($draft['slug']);
        $return = $this->directoryTarget(true);
        $path = $route . ($id ? '/'.(int) $id.'/edit' : '/create');
        $target = $path;
        if (!$id && ($input['source_modal'] ?? '') === 'studio_role_create' && $return !== 'profile') {
            $draft['source_modal'] = 'studio_role_create';
            $path = $route;
            $target = $return;
        }
        $token = $this->retryStore()::issue(session(), $path, [
            'record_revision'=>$revision, 'return_to'=>$return, 'draft'=>$draft, 'errors'=>$errors, 'error'=>$errors ? null : 'roleSaveError',
        ]);
        return redirect()->to(base_url($target.(str_contains($target, '?') ? '&' : '?').'retry='.$token));
    }

    public function delete($id)
    {
        if (!$this->canManageRoles()) {
             if ($this->request->isAJAX()) return $this->response->setJSON(['success' => false, 'message' => lang('UserRole.roleDenied')]);
             return redirect()->to('/dashboard')->with('error', lang('UserRole.roleDenied'));
        }

        $role = $this->roleModel->find($id);
        if ($reason = $this->roleRestriction($role)) {
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => false, 'message' => lang($reason)]);
            }
            return redirect()->to(base_url($this->directoryTarget(true)))->with('error', lang($reason));
        }

        try {
            $success = $this->roleModel->deleteRole($id, $this->reviewedRecordRevision());
        } catch (RecordChanged) {
            return $this->staleRoleAction();
        }

        if ($this->request->isAJAX()) {
            return $this->response->setJSON(['success' => $success, 'message' => $success ? lang('Studio.noticeRoleDeleted') : lang('UserRole.roleDeleteError')]);
        }

        return redirect()->to(base_url($this->directoryTarget(true)))
            ->with($success ? 'success' : 'error', lang($success ? 'Studio.noticeRoleDeleted' : 'UserRole.roleDeleteError'));
    }

    /**
     * Show role details
     */
    public function show($id)
    {
        // Check if user can manage roles
        if (!$this->canManageRoles()) {
            return redirect()->to('/dashboard')->with('error', lang('UserRole.roleDenied'));
        }

        $role = $this->roleModel->findReadableRole($id, session()->get('active_clinic_id'), session()->get('global_mode') === true);
        if (!$role) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $grants = [];
        try {
            foreach ($this->roleModel->grantedPermissions($role['id']) as $permission) {
                $grants[$permission['module']][] = $permission;
            }
        } catch (\Throwable $error) {
            log_message('error', 'ROLE_PERMISSIONS_UNAVAILABLE');
            $grants = null;
        }
        $clinic = session('global_mode') === true ? null : (int) session('active_clinic_id');
        $labels = $this->roleModel->pageLabels([$role], $clinic);
        return $this->view('roles/show', [
            'title' => lang('UserRole.permissions') . ' · ' . $labels->name($role),
            'roleLabel' => $labels->name($role, scopeVisible: true),
            'role' => $role,
            'grants' => $grants,
            'categories' => Permissions::getCategories(),
            'actionLabels' => Permissions::getActionLabels(),
            'rolesRoute' => $this->getRolesRoute(),
            'return_to' => $this->directoryTarget(),
            'canEdit' => !$this->roleRestriction($role) && $this->hasPermission('users', 'edit'),
        ]);
    }

    /**
     * Get role permissions (AJAX)
     */
    public function getPermissions($id)
    {
        // View-only permissions fetch is okay for tenant admins to see what roles do
        if (!$this->canManageRoles()) {
            return $this->response->setJSON(['error' => 'Permission denied']);
        }

        $role = $this->roleModel->findReadableRole($id, session()->get('active_clinic_id'), session()->get('global_mode') === true);
        if (!$role) {
            return $this->response->setStatusCode(404)->setJSON(['error' => 'Role not found']);
        }
        $role = $this->roleModel->getWithPermissions($role['id']);

        return $this->response->setJSON([
            'success' => true,
            'permissions' => array_column($role['permissions'], 'id')
        ]);
    }

    /**
     * Get role statistics
     */
    public function stats()
    {
        // Statistics view is okay for tenant admins
        if (!$this->canManageRoles()) {
            return redirect()->to('/dashboard')->with('error', lang('UserRole.roleDenied'));
        }

        return redirect()->to('/' . $this->getRolesRoute());
    }

    private function staleRoleAction()
    {
        $message = lang('UserRole.roleReviewList');
        if (!$this->request->isAJAX()) {
            return redirect()->to(base_url($this->directoryTarget(true)))->with('error', $message);
        }
        return $this->response->setStatusCode(409)->setJSON([
            'success' => false, 'message' => $message, 'requires_review' => true,
        ]);
    }

    /**
     * Toggle role status
     */
    public function toggleStatus($id)
    {
        if ($response = $this->ensureControlPlane()) return $response;

        $role = $this->roleModel->find($id);

        if (!$role || $role['clinic_id'] !== null) {
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => false, 'message' => lang('UserRole.roleUnavailable')]);
            }
            return redirect()->to('/' . $this->getRolesRoute())->with('error', lang('UserRole.roleUnavailable'));
        }

        // Prevent toggling Super Admin role status
        if ($role['slug'] === 'super_admin') {
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => false, 'message' => lang('UserRole.roleProtected')]);
            }
            return redirect()->to('/' . $this->getRolesRoute())->with('error', lang('UserRole.roleProtected'));
        }

        $newStatus = $role['is_active'] ? 0 : 1;
        // A stale quick action must not reverse a change made by another administrator.
        $intent = json_decode((string) $this->request->getBody(), true);
        if (($intent['status'] ?? null) !== $newStatus) {
            return $this->staleRoleAction();
        }
        try {
            $success = $this->roleModel->updateWithPermissions(
                $id, ['is_active' => $newStatus], [], $role, $this->reviewedRecordRevision(), $restricted, $roster
            );
        } catch (RecordChanged) {
            return $this->staleRoleAction();
        }

        $message = $success ? lang('Studio.noticeRoleUpdated') : lang(!empty($roster) ? 'UserRole.rosterRestricted' : ($restricted ? 'UserRole.additionalRestricted' : 'UserRole.errorUpdatingRoleStatus'));
        if ($this->request->isAJAX()) {
            return $this->response->setJSON(['success' => $success, 'message' => $message]);
        }
        return redirect()->to('/' . $this->getRolesRoute())->with($success ? 'success' : 'error', $message);
    }
}
