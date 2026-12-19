<?php

namespace App\Controllers;

use App\Libraries\BookingDraft;

use App\Models\IonAuthModel;
use App\Models\RoleModel;
use App\Models\UserModel;
use App\Models\UserRoleModel;
use App\Models\PermissionModel;
use App\Models\ProviderPayoutModel;
use App\Models\ProviderPayoutPaymentModel;
use App\Models\ClinicUserModel;
use App\Services\PermissionService;
use App\Libraries\IonAuth;

class Users extends BaseController
{
    protected $ionAuthModel;
    protected $ionAuth;
    protected $roleModel;
    protected $userRoleModel;
    protected $permissionModel;
    protected $permissionService;
    protected $clinicUserModel;
    protected $providerPayoutModel;
    protected $providerPayoutPaymentModel;

    public function __construct()
    {
        $this->ionAuthModel = new IonAuthModel();
        $this->ionAuth = new IonAuth();
        $this->roleModel = new RoleModel();
        $this->userRoleModel = new UserRoleModel();
        $this->permissionModel = new PermissionModel();
        $this->permissionService = new PermissionService();
        $this->clinicUserModel = new ClinicUserModel();
        $this->providerPayoutModel = new ProviderPayoutModel();
        $this->providerPayoutPaymentModel = new ProviderPayoutPaymentModel();
    }

    /**
     * Return minimal account eligibility for authorized clinic user creation.
     *
     * Tenant authority is required; profiles, ids and foreign memberships are never returned.
     */
    public function checkEmail()
    {
        $currentClinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if ($currentClinicId <= 0 || session()->get('global_mode') === true) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $currentUser = $this->getCurrentUser();
        if (!$currentUser || !$this->permissionService->hasPermission($currentUser->id, 'users', 'create')) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'PERMISSION_DENIED']);
        }

        $authority = (new \App\Services\ClinicMembershipService())->authorizeActor($currentClinicId, (int) $currentUser->id, 'create');
        if (!$authority['authorized']) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'PERMISSION_DENIED']);
        }

        $email = trim((string) ($this->request->getGet('email') ?? $this->request->getPost('email')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->response->setJSON(['exists' => false, 'in_current_clinic' => false]);
        }

        $userModel = new UserModel();
        $user = $userModel->where('email', $email)->first();
        if (!$user) {
            return $this->response->setJSON(['exists' => false, 'in_current_clinic' => false]);
        }

        $inCurrentClinic = false;
        $membership = $this->clinicUserModel->withoutTenantScope()
            ->where('clinic_id', $currentClinicId)
            ->where('user_id', $user['id'])
            ->where('status', 'active')
            ->first();
        if ($membership) {
            $inCurrentClinic = true;
        }

        return $this->response->setJSON([
            'exists' => true,
            'in_current_clinic' => $inCurrentClinic,
        ]);
    }

    public function index()
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return redirect()->to('/clinic/select');
            }

            $query = $this->request->getGet();
            $status = $query['status'] ?? '';
            $filters = [
                'search' => is_string($query['search'] ?? null) ? trim($query['search']) : '',
                'role' => max(0, (int) filter_var($query['role'] ?? null, FILTER_VALIDATE_INT)),
                'status' => in_array($status, ['active', 'inactive'], true) ? $status : '',
            ];
            $data = (new \App\Models\UserModel())->staffPage(
                (int) $clinicId, $filters, (int) filter_var($query['page'] ?? null, FILTER_VALIDATE_INT)
            );
            $bookable = [];
            if (has_permission('appointments', 'create')) {
                try {
                    $bookable = (new \App\Services\ProviderDirectoryService())->bookableStaffIds(
                        (int) $clinicId, array_column($data['users'], 'id')
                    );
                } catch (\Throwable $e) {
                    log_message('warning', 'Staff availability unavailable: {exceptionClass}', ['exceptionClass' => get_class($e)]);
                }
            }
            foreach ($data['users'] as $user) {
                $user->role_name = $this->displayRole(['name' => $user->role_name, 'slug' => $user->slug])['name'];
            }
            $roles = $this->roleModel->getAssignableRolesForClinic($clinicId, true);
            $data += [
                'title' => 'User Management',
                'bookable' => array_fill_keys($bookable, true),
                'roles' => array_map([$this, 'displayRole'], $roles),
                'departments' => $this->getDepartments(),
                'current_user' => $this->getCurrentUser(),
                'loadSelect2' => true,
            ];

            return $this->view('users/index', $data);
        } catch (\Exception $e) {
            // Log the error
            log_message('error', 'USER_INDEX_FAILED');
            
            // Return a simplified version
            $data = [
                'title' => 'User Management',
                'users' => [],
                'available_groups' => [],
                'total_users' => 0,
                'active_users' => 0,
                'inactive_users' => 0,
                'loadSelect2' => true,
                'error' => 'Unable to load user data. Please check the database connection.'
            ];

            return $this->view('users/index', $data);
        }
    }

    public function create()
    {
        $clinicId = session()->get('active_clinic_id');
        $fromHours = $this->request->getGet('from') === 'hours' && has_permission('settings', 'view');
        $booking = $this->request->getGet('resume_booking');
        $bookingKey = $booking !== null ? $this->bookingSetupKey($booking) : null;
        if ($booking !== null && (!$fromHours || !$bookingKey)) {
            return redirect()->to(base_url('appointment/create'))->with('error', lang('DoctorScheduleSettings.bookingExpired'));
        }

        $roleModel = new \App\Models\RoleModel();
        $rolesData = $roleModel->getAssignableRolesForClinic($clinicId, true);

        $doctorOnly = $fromHours || $this->request->getGet('from') === 'doctors';
        $defaultRole = null;
        $doctorRetry = [];
        if ($doctorOnly) {
            if ($bookingKey) {
                $doctorRetry = session()->getTempdata($bookingKey)['doctorRetry'] ?? [];
            } elseif ((session('doctor_retry')['scope'] ?? null) === [(int) $clinicId, (int) $this->ionAuth->getUserId(), $this->request->getGet('from')]) {
                $doctorRetry = session('doctor_retry');
            }
            $rolesData = array_filter($rolesData, static fn(array $role): bool =>
                \App\Services\ProviderDirectoryService::isDoctorRole((string) $role['slug'], (int) ($role['is_doctor'] ?? 0)));
            $standard = array_filter($rolesData, static fn(array $role): bool => $role['slug'] === 'doctor');
            if (count($standard) === 1) {
                $defaultRole = reset($standard)['id'];
            }
        }
        $roles = [];
        foreach ($rolesData as $role) {
            $roles[$role['id']] = $this->displayRole($role)['name'];
        }
        
        $data = [
            'doctorOnly' => $doctorOnly,
            'title' => lang($doctorOnly ? 'DoctorScheduleSettings.addDoctor' : 'UserRole.createNewUser'),
            'fromHours' => $fromHours,
            'resumeBooking' => $booking,
            'doctorRetry' => $doctorRetry,
            'defaultRole' => $defaultRole,
            'roles' => $roles,
            'departments' => $this->getDepartments(),
            'loadSelect2' => true,
            'return_to' => $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['users']),
        ];

        return $this->view('users/create', $data);
    }

    private function bookingSetupKey(mixed $token): ?string
    {
        $key = BookingDraft::key($token, (int) $this->ionAuth->getUserId());
        if (!$key || !has_permission('users', 'create')) {
            return null;
        }
        return (session()->getTempdata($key)['step'] ?? null) === 'doctor' ? $key : null;
    }

    public function store()
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if ($clinicId <= 0) {
            return redirect()->to('/clinic/select');
        }

        $currentUser = $this->getCurrentUser();
        if (!$currentUser || !$this->permissionService->hasPermission($currentUser->id, 'users', 'create')) {
            return redirect()->back()->with('error', lang('UserRole.membershipOperationDenied'));
        }

        $rules = [
            'first_name' => ['label' => 'UserRole.firstName', 'rules' => 'required|min_length[2]|max_length[50]'],
            'last_name' => ['label' => 'UserRole.lastName', 'rules' => 'required|min_length[2]|max_length[50]'],
            'email' => ['label' => 'UserRole.email', 'rules' => 'required|valid_email'],
            'password' => ['label' => 'UserRole.password', 'rules' => 'required|string|min_length[8]|max_length[255]'],
            'password_confirm' => ['label' => 'UserRole.confirmPassword', 'rules' => 'required|string|matches[password]'],
            'role' => ['label' => 'UserRole.role', 'rules' => 'required|integer'],
            'phone' => ['label' => 'UserRole.phone', 'rules' => 'permit_empty|min_length[10]|max_length[20]'],
            'department' => ['label' => 'UserRole.department', 'rules' => 'permit_empty|max_length[100]'],
            'hire_date' => ['label' => 'UserRole.hireDateRequired', 'rules' => 'permit_empty|string'],
        ];

        $returnToHours = $this->request->getPost('from') === 'hours' && has_permission('settings', 'view');
        $booking = $this->request->getPost('resume_booking');
        $bookingKey = $booking !== null ? $this->bookingSetupKey($booking) : null;
        if ($booking !== null && (!$returnToHours || !$bookingKey)) {
            return redirect()->to(base_url('appointment/create'))->with('error', lang('DoctorScheduleSettings.bookingExpired'));
        }
        $doctorOnly = $returnToHours || $this->request->getPost('from') === 'doctors';
        $withoutLogin = $doctorOnly && $this->request->getPost('with_login') !== '1';
        if ($withoutLogin) {
            unset($rules['email'], $rules['password'], $rules['password_confirm']);
        }
        if (!$this->validateCredentialForm($rules)) {
            return $this->retryCreate($doctorOnly, $bookingKey, 'errors', $this->validator->getErrors());
        }

        $roleId = (int) $this->request->getPost('role');
        $userData = [
            'doctor_only' => $doctorOnly,
            'first_name' => (string) $this->request->getPost('first_name'),
            'last_name' => (string) $this->request->getPost('last_name'),
            'email' => (string) $this->request->getPost('email'),
            'password' => (string) $this->request->getPost('password'),
            'phone' => (string) ($this->request->getPost('phone') ?: ''),
            'department' => (string) ($this->request->getPost('department') ?: ''),
            'hire_date' => (string) ($this->request->getPost('hire_date') ?: ''),
        ];

        $membershipService = new \App\Services\ClinicMembershipService();
        $result = $membershipService->createMemberWithIdentity($clinicId, $userData, $roleId, (int) $currentUser->id, $withoutLogin);

        if (!$result['success']) {
            return $this->retryCreate($doctorOnly, $bookingKey, 'error', $result['message']);
        }

        if ($booking !== null) {
            // Retire the submitted setup form before returning, even if the GET is delayed.
            $draft = session()->getTempdata($bookingKey);
            session()->removeTempdata($bookingKey);
            unset($draft['doctorRetry']);
            $draft['step'] = 'return';
            $draft['provider_user_id'] = $result['user_id'] ?? null;
            $next = BookingDraft::issue($draft, (int) $currentUser->id);
            if (!$next) {
                return redirect()->to(base_url('appointment/create'))->with('error', lang('DoctorScheduleSettings.bookingExpired'));
            }
            return $this->redirectAfterWorkflow('appointment/create?resume_booking=' . $next, [], null, false)
                ->with('success', $result['message']);
        }
        if ($returnToHours) {
            return $this->redirectAfterWorkflow('settings?tab=hours', [], null, false)
                ->with('success', $result['message']);
        }
        if ($doctorOnly && has_permission('users', 'view')) {
            return redirect()->to(site_url('users/'.(int) $result['user_id'].'?tab=profile'))->with('success', $result['message']);
        }
        $returnTo = $this->workflowReturnTo(['users']) ?? 'users';
        return $this->redirectAfterWorkflow($returnTo, ['users'])->with('success', $result['message']);
    }

    private function retryCreate(bool $doctorOnly, ?string $bookingKey, string $type, array|string $error)
    {
        if (!$doctorOnly) {
            $this->flashCreateInput();
            return redirect()->back()->with($type, $error);
        }

        $fields = ['first_name', 'last_name', 'phone', 'role'];
        if ($this->request->getPost('with_login') === '1') {
            array_push($fields, 'with_login', 'email');
        }
        $retry = ['input' => array_filter($this->request->getPost($fields), 'is_string'), $type => $error];
        if ($bookingKey) {
            $draft = session()->getTempdata($bookingKey);
            $draft['doctorRetry'] = $retry;
            session()->set($bookingKey, $draft);
            return redirect()->to(base_url('users/create?from=hours&resume_booking=' . $this->request->getPost('resume_booking')));
        }
        $retry['scope'] = [(int) session('active_clinic_id'), (int) $this->ionAuth->getUserId(), $this->request->getPost('from')];
        return redirect()->back()->with('doctor_retry', $retry);
    }

    private function flashCreateInput(): void
    {
        $this->flashFormInput(['first_name', 'last_name', 'email', 'phone', 'department', 'hire_date', 'role', 'with_login']);
    }

    public function show($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        // Use tenant-aware model fetch
        $userModel = new \App\Models\UserModel();
        $userArray = $userModel->findByClinic($clinicId, $id);
        
        if (!$userArray) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('User not found');
        }
        
        $user = (object)$userArray;

        // Get role strictly from clinic_users membership
        $membership = $this->clinicUserModel->withoutTenantScope()
            ->where('clinic_id', $clinicId)
            ->where('user_id', $id)
            ->first();
        $membershipStatus = $membership['status'] ?? ($user->membership_status ?? 'inactive');
        $user->membership_status = $membershipStatus;
        $user->is_globally_disabled = (int) ($user->active ?? 0) !== 1;
        $userRole = $this->membershipRole($membership, (int) $clinicId);
        $currentRoleId = (int) ($userRole['id'] ?? 0);
        $user->display_roles = $userRole ? [$this->displayRole($userRole)] : [];

        $assignableRoles = $this->roleModel->getAssignableRolesForClinic($clinicId, true);

        $currentUserData = $this->getUserDataForView();
        $currentLoggedInUser = $currentUserData['user'] ?? null;
        $isSelf = (int) $id === (int) ($currentLoggedInUser->id ?? 0);

        $canViewFinance = has_permission('finance', 'view');
        $scheduleProvider = null;
        if ($membershipStatus === 'active') {
            try {
                $directory = new \App\Services\ProviderDirectoryService();
                $scheduleProvider = $directory->listForClinic((int) $clinicId, false, (int) $id)[0] ?? null;
            } catch (\Throwable $e) {
                log_message('warning', 'Staff availability unavailable: {exceptionClass}', ['exceptionClass' => get_class($e)]);
            }
        }
        $workspace = null;
        if ($scheduleProvider || ($userRole && \App\Services\ProviderDirectoryService::isDoctorRole($userRole['slug'], (int) $userRole['is_doctor']))) {
            $workspace = (new \App\Services\DoctorWorkspace(\Config\Database::connect()))->read(
                (int) $clinicId, (int) $id, (string) $this->request->getGet('tab'), (int) $this->request->getGet('page')
            );
            $canViewFinance = $workspace['tab'] === 'finance';
        }
        $localDoctor = $manageLogin = false;
        if ($scheduleProvider && !$isSelf && $workspace['tab'] === 'profile' && has_permission('users', 'edit')
            && !session('global_mode') && !session('is_impersonating') && !session('impersonated_clinic_id')) {
            $members = new \App\Services\ClinicMembershipService();
            $localDoctor = $members->localDoctor((int) $clinicId, (int) $id);
            $manageLogin = $localDoctor && has_permission('users','create')
                && (!$user->email || $user->active || $members->disabledHere((int) $clinicId, (int) $id));
        }
        $data = [
            'localDoctor' => $localDoctor,
            'manageLogin' => $manageLogin,
            'workspace' => $workspace,
            'schedule_provider' => $scheduleProvider,
            'title' => 'User Details',
            'viewed_user' => $user,
            'viewed_user_roles' => $user->display_roles,
            'assignable_roles' => $assignableRoles,
            'departments' => $this->getDepartments(),
            'current_role_id' => $currentRoleId,
            'is_self' => $isSelf,
            'membership_status' => $membershipStatus,
            'rosterReturn' => $membershipStatus === 'inactive' && $user->email && !$user->active
                && !session('global_mode') && !session('is_impersonating') && !session('impersonated_clinic_id')
                && (new \App\Services\ClinicMembershipService())->canReturnWithoutLogin((int) $clinicId, (int) $id),
            'is_globally_disabled' => $user->is_globally_disabled,
            'provider_finance_summary' => $canViewFinance ? $this->providerPayoutModel->getSummaryByProviderUserId((int) $clinicId, (int) $id) : [],
            'provider_payout_rows' => $canViewFinance ? $this->providerPayoutModel->getRowsByProviderUserId((int) $clinicId, (int) $id) : [],
            'provider_payment_rows' => $canViewFinance ? $this->providerPayoutPaymentModel->getRowsByProviderUserId((int) $clinicId, (int) $id) : [],
            'loadSelect2' => true,
            'return_to' => $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['users', 'finance']),
        ];
        
        // Add current user data for view without overwriting the user being viewed
        $data['current_user'] = $currentLoggedInUser;
        $data['user_groups'] = $currentUserData['user_groups'];

        return $this->view('users/show', $data);
    }

    public function manageDoctor(int $id)
    {
        $action = $this->request->getPost('doctor_action');
        $rules = match ($action) {
            'details' => ['first_name'=>'required|string|min_length[2]|max_length[50]',
                'last_name'=>'required|string|min_length[2]|max_length[50]', 'phone'=>'permit_empty|string|min_length[10]|max_length[20]'],
            'grant' => ['email'=>'required|string|valid_email|max_length[254]', 'password'=>'required|string|min_length[8]|max_length[255]',
                'password_confirm'=>'required|string|matches[password]'],
            default => [],
        };
        $back = site_url("users/$id?tab=profile");
        if ($rules && !$this->validateCredentialForm($rules)) {
            $this->flashCreateInput();
            return redirect()->to($back)->with('error', implode(' ', $this->validator->getErrors()));
        }
        $result = (new \App\Services\ClinicMembershipService())->manageDoctor(
            (int) session('active_clinic_id'), $id, (int) $this->ionAuth->getUserId(),
            is_string($action) ? $action : '', $this->request->getPost()
        );
        return redirect()->to($back)->with($result['success'] ? 'success' : 'error', $result['message']);
    }

    public function linkEmployee(int $id)
    {
        $employee = \App\Services\ClinicSchedulingSettings::positiveInt($this->request->getPost('employee_id'), PHP_INT_MAX);
        $workspace = new \App\Services\DoctorWorkspace(\Config\Database::connect());
        $create = $this->request->getPost('create_employee') === '1' && $this->request->getPost('employee_id') === null;
        if ((!$employee && !$create) || !$workspace->linkEmployee((int) session('active_clinic_id'), $id, $employee, (int) $this->ionAuth->getUserId())) {
            return redirect()->back()->with('error', lang('Finance.employeeSelectionUnavailable'));
        }
        return redirect()->to(site_url("users/$id?tab=finance"))->with('success', lang('Finance.employeeSaved'));
    }

    public function edit($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $userModel = new \App\Models\UserModel();
        $userArray = $userModel->findByClinic($clinicId, $id);
        
        if (!$userArray) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('User not found');
        }
        
        $currentUser = $this->getCurrentUser();
        if ((int) $id === (int) ($currentUser->id ?? 0)) {
            return redirect()->to('profile');
        }
        $user = (object)$userArray;

        // Get user role strictly from clinic_users
        $membership = $this->clinicUserModel->withoutTenantScope()
            ->where('clinic_id', $clinicId)
            ->where('user_id', $id)
            ->first();
        $membershipStatus = $membership['status'] ?? ($user->membership_status ?? 'inactive');
        $user->membership_status = $membershipStatus;
        $user->is_globally_disabled = (int) ($user->active ?? 0) !== 1;
        $userRole = $this->membershipRole($membership, (int) $clinicId);
        $currentRoleId = (int) ($userRole['id'] ?? 0);
        $user->roles = $userRole ? [['role_id' => $currentRoleId, 'role_name' => $userRole['name'], 'role_slug' => $userRole['slug']]] : [];
        $user->current_role_id = $currentRoleId;
        
        // Get all available roles from roles table
        $clinicId = session()->get('active_clinic_id');
        $roleModel = new \App\Models\RoleModel();
        $rolesData = $roleModel->getAssignableRolesForClinic($clinicId, true);
        
        // Convert roles to format for the view
        $roles = [];
        foreach ($rolesData as $role) {
            $roles[$role['id']] = $this->displayRole($role)['name'];
        }

        // Prepare data for the view
        $data = [
            'title' => 'Edit User',
            'credentiallessDoctor' => $user->email === null && $userRole
                && \App\Services\ProviderDirectoryService::isDoctorRole($userRole['slug'], (int) $userRole['is_doctor']),
            'edited_user' => $user, // Keep the target separate from the layout actor.
            'roles' => $roles,
            'departments' => $this->getDepartments(),
            'is_self' => false,
            'membership_status' => $membershipStatus,
            'rosterReturn' => $membershipStatus === 'inactive' && $user->email && !$user->active
                && !session('global_mode') && !session('is_impersonating') && !session('impersonated_clinic_id')
                && (new \App\Services\ClinicMembershipService())->canReturnWithoutLogin((int) $clinicId, (int) $id),
            'is_globally_disabled' => $user->is_globally_disabled,
            'return_to' => $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['users']),
        ];
        
        // Add current user data without conflicts
        $data['current_user'] = $currentUser;
        $data['user_groups'] = $this->getUserGroups();

        return $this->view('users/edit', $data);
    }

    public function update($id)
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if ($clinicId <= 0) {
            return redirect()->to('/clinic/select');
        }
        // This endpoint owns one clinic-role intent. Global identity belongs to Profile/recovery.
        foreach (['first_name', 'last_name', 'email', 'phone', 'password', 'password_confirm', 'new_password', 'active', 'status'] as $field) {
            if ($this->request->getPost($field) !== null) {
                return redirect()->back()->with('error', lang('UserRole.identityManagedByOwner'));
            }
        }
        if (!$this->validate(['role' => 'required|is_natural_no_zero'])) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }
        $membershipService = new \App\Services\ClinicMembershipService();
        $result = $membershipService->replaceRole(
            $clinicId, (int) $id, (int) $this->request->getPost('role'), (int) ($this->getCurrentUser()->id ?? 0)
        );
        if (!$result['success']) {
            $redirect = redirect()->back()->withInput()->with('error', $result['message']);
            if (($result['code'] ?? '') === 'invalid_role') {
                $redirect->with('errors', ['role' => $result['message']]);
            }
            return $redirect;
        }
        // The detail and list routes require a separate view grant.
        if (!has_permission('users', 'view')) {
            return $this->redirectAfterWorkflow('users/' . (int) $id . '/edit', [], null, false)
                ->with('success', $result['message']);
        }
        return $this->redirectAfterWorkflow('users/' . (int) $id, ['users'])->with('success', $result['message']);
    }

    public function delete($id)
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if ($clinicId <= 0) {
            if ($this->request->isAJAX()) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }
            return redirect()->to('/clinic/select');
        }

        $currentUserId = (int) ($this->getCurrentUser()->id ?? 0);
        $membershipService = new \App\Services\ClinicMembershipService();
        $result = $membershipService->removeMembership($clinicId, (int) $id, $currentUserId);

        if ($this->request->isAJAX()) {
            $status = $result['success'] ? 200 : 422;
            return $this->response->setStatusCode($status)->setJSON([
                'success' => $result['success'],
                'message' => $result['message'],
            ]);
        }

        if (!$result['success']) {
            return redirect()->back()->with('error', $result['message']);
        }

        return redirect()->to(base_url('users'))->with('success', $result['message']);
    }

    public function changePassword($id)
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if ($clinicId <= 0) {
            return redirect()->to('/clinic/select');
        }

        $currentUserId = (int) ($this->getCurrentUser()->id ?? 0);
        if ((int) $id !== $currentUserId) {
            return redirect()->back()->with('error', lang('UserRole.cannotResetOtherUserPassword'));
        }

        $userModel = new \App\Models\UserModel();
        $userArray = $userModel->findByClinic($clinicId, $id);
        
        if (!$userArray) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('User not found');
        }
        
        $user = (object) $userArray;

        $data = [
            'title' => 'Change Password',
            'user' => $user,
            'return_to' => $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['users']),
        ];

        return $this->view('users/change_password', $data);
    }

    public function updatePassword($id)
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if ($clinicId <= 0) {
            return redirect()->to('/clinic/select');
        }

        $currentUserId = (int) ($this->getCurrentUser()->id ?? 0);
        if ((int) $id !== $currentUserId) {
            return redirect()->back()->with('error', lang('UserRole.cannotResetOtherUserPassword'));
        }

        $rules = [
            'current_password' => ['label' => 'UserRole.currentPasswordRequired', 'rules' => 'required|string'],
            'new_password' => ['label' => 'UserRole.newPassword', 'rules' => 'required|string|min_length[8]|max_length[255]'],
            'confirm_password' => ['label' => 'UserRole.confirmPassword', 'rules' => 'required|string|matches[new_password]'],
        ];

        if (!$this->validateCredentialForm($rules)) {
            return redirect()->back()->with('errors', $this->validator->getErrors());
        }

        if ($this->ionAuth->changePassword((string) $this->getCurrentUser()->email, $this->request->getPost('current_password'), $this->request->getPost('new_password'))) {
            return $this->redirectAfterWorkflow('users/' . (int) $id, ['users'])->with('success', lang('Studio.noticePasswordSaved'));
        } else {
            return redirect()->back()->with('error', lang('IonAuth.password_change_unsuccessful'));
        }
    }

    public function toggleStatus($id)
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if ($clinicId <= 0) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $membership = $this->clinicUserModel->withoutTenantScope()
            ->where('clinic_id', $clinicId)
            ->where('user_id', $id)
            ->first();

        if (!$membership) {
            return $this->response->setStatusCode(404)->setJSON(['success' => false, 'code' => 'membership_not_found', 'message' => lang('UserRole.membershipOperationDenied')]);
        }

        // A repeated confirmation must keep the intent of the rendered control.
        $status = json_decode((string) $this->request->getBody(), true)['status'] ?? null;
        if (!in_array($status, [0, 1], true)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false, 'message' => lang('UserRole.membershipOperationDenied'),
            ]);
        }
        $newStatus = $status === 1 ? 'active' : 'inactive';

        $currentUserId = (int) ($this->getCurrentUser()->id ?? 0);
        $membershipService = new \App\Services\ClinicMembershipService();
        $result = $membershipService->updateStatus($clinicId, (int) $id, $newStatus, $currentUserId);

        if (!$result['success']) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => $result['message'],
            ]);
        }

        return $this->response->setJSON([
            'success' => true,
            'message' => lang('UserRole.membershipSaved'),
            'new_status' => $newStatus,
        ]);
    }

    public function inlineUpdate($id)
    {
        return $this->response->setStatusCode(403)->setJSON([
            'success' => false, 'code' => 'identity_owner_required',
            'message' => lang('UserRole.identityManagedByOwner'),
        ]);
    }

    public function inlineUpdateRole($id)
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if ($clinicId <= 0) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $roleId = (int) $this->request->getPost('role_id');
        if ($roleId <= 0) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => 'Invalid role selected.']);
        }

        $currentUserId = (int) ($this->getCurrentUser()->id ?? 0);
        $membershipService = new \App\Services\ClinicMembershipService();
        $result = $membershipService->replaceRole($clinicId, (int) $id, $roleId, $currentUserId);

        if (!$result['success']) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => $result['message'],
            ]);
        }

        // The inline form reloads the profile, where Studio announces this status.
        session()->setFlashdata('success', $result['message']);
        return $this->response->setJSON([
            'success' => true,
            'message' => $result['message'],
        ]);
    }

    public function inlineResetPassword($id)
    {
        return $this->response->setStatusCode(403)->setJSON([
            'success' => false,
            'message' => lang('UserRole.cannotResetOtherUserPassword'),
        ]);
    }

    public function getUserStats()
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if ($clinicId <= 0) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        return $this->response->setJSON($this->clinicUserModel->getMembershipStatsByClinic($clinicId));
    }

    private function getDepartments()
    {
        return [
            'dental' => 'General Dentistry',
            'orthodontics' => 'Orthodontics',
            'oral_surgery' => 'Oral Surgery',
            'periodontics' => 'Periodontics',
            'pediatrics' => 'Pediatric Dentistry',
            'general' => 'General Practice',
        ];
    }

    // ==================== RBAC METHODS ====================

    /**
     * Check if user can manage users (with RBAC fallback to IonAuth)
     */
    private function canManageUsers()
    {
        try {
            $user = $this->isLoggedIn() ? $this->getCurrentUser() : null;
            return $user && $this->permissionService
                ? $this->permissionService->canManageUsers((int) $user->id) : false;
        } catch (\Throwable $e) {
            log_message('error', 'User management authority unavailable.');
            return false;
        }
    }

    /**
     * Get user roles strictly scoped to active clinic membership
     */
    private function displayRole($role)
    {
        $row = (array) $role;
        if (($row['slug'] ?? '') === 'doctor' && ($row['name'] ?? '') === 'Doctor') {
            $row['name'] = lang('UserRole.doctor');
        }
        return $row;
    }

    private function membershipRole(?array $membership, int $clinicId): ?array
    {
        $roleId = (int) ($membership['role_id'] ?? 0);
        return $roleId > 0 ? $this->roleModel->findReadableRole($roleId, $clinicId) : null;
    }

    public function getUserRoles($userId)
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if ($clinicId <= 0) {
            return [];
        }

        try {
            $membership = $this->clinicUserModel->withoutTenantScope()
                ->where('clinic_id', $clinicId)
                ->where('user_id', $userId)
                ->first();

            if (!$membership || empty($membership['role_id'])) {
                return [];
            }

            $role = $this->membershipRole($membership, $clinicId);
            return $role ? [$role] : [];
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Get user permissions
     */
    public function getUserPermissions($userId = null)
    {
        try {
            if (!$userId) {
                $user = $this->getCurrentUser();
                if (!$user) {
                    return [];
                }
                $userId = $user->id;
            }
            
            return $this->permissionService->getUserPermissions($userId);
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Assign role to user (AJAX) - delegates to ClinicMembershipService::replaceRole
     */
    public function assignRole()
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if ($clinicId <= 0) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $userId = (int) $this->request->getPost('user_id');
        $roleId = (int) $this->request->getPost('role_id');
        $currentUserId = (int) ($this->getCurrentUser()->id ?? 0);

        $membershipService = new \App\Services\ClinicMembershipService();
        $result = $membershipService->replaceRole($clinicId, $userId, $roleId, $currentUserId);

        $status = $result['success'] ? 200 : 422;
        return $this->response->setStatusCode($status)->setJSON($result);
    }

    /**
     * Remove role from user (AJAX) - delegates to ClinicMembershipService::removeMembership
     */
    public function removeRole()
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if ($clinicId <= 0) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $userId = (int) $this->request->getPost('user_id');
        $currentUserId = (int) ($this->getCurrentUser()->id ?? 0);

        $membershipService = new \App\Services\ClinicMembershipService();
        $result = $membershipService->removeMembership($clinicId, $userId, $currentUserId);

        $status = $result['success'] ? 200 : 422;
        return $this->response->setStatusCode($status)->setJSON($result);
    }

    /**
     * Direct permission overrides are denied for tenant users.
     */
    public function grantPermission()
    {
        return $this->response->setStatusCode(403)->setJSON([
            'success' => false,
            'message' => 'Direct permission overrides are denied for tenant users.',
        ]);
    }

    /**
     * Direct permission overrides are denied for tenant users.
     */
    public function revokePermission()
    {
        return $this->response->setStatusCode(403)->setJSON([
            'success' => false,
            'message' => 'Direct permission overrides are denied for tenant users.',
        ]);
    }

    /**
     * Get user permissions for display (AJAX)
     */
    public function getUserPermissionsAjax($userId = null)
    {
        if (!$this->canManageUsers()) {
            return $this->response->setJSON(['success' => false, 'message' => 'You do not have permission to manage users.']);
        }

        if (!$userId) {
            $userId = (int) $this->request->getPost('user_id');
        }
        
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if (!$this->clinicUserModel->isUserInClinic($clinicId, $userId)) {
             return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'User not found in this clinic']);
        }

        $permissions = $this->getUserPermissions($userId);
        $roles = $this->getUserRoles($userId);

        return $this->response->setJSON([
            'success' => true,
            'permissions' => $permissions,
            'roles' => $roles
        ]);
    }
}
