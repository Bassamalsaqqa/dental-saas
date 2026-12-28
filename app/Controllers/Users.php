<?php

namespace App\Controllers;

use App\Libraries\BookingDraft;
use App\Libraries\DirectoryReturn;
use App\Libraries\FormRetry;
use App\Libraries\RecordRevision;
use App\Services\ClinicMembershipService;
use App\Services\MembershipReview;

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

        $authority = (new ClinicMembershipService())->authorizeActor($currentClinicId, (int) $currentUser->id, 'create');
        if (!$authority['authorized']) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'PERMISSION_DENIED']);
        }

        $value = $this->request->getGet('email') ?? $this->request->getPost('email');
        $email = is_string($value) ? trim($value) : '';
        $this->response->noCache();
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->response->setStatusCode(422)->setJSON([
                'error' => ['code' => 'invalid_email', 'message' => lang('Studio.checkEmailAddress')],
            ]);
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

    private function inClinic(int $clinic): bool
    {
        return $this->permissionService->allowsClinicWork((int) $this->ionAuth->getUserId(), $clinic);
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
            ['roles' => $roles, 'names' => $names] = $this->roleModel->staffRoleDirectory((int) $clinicId);
            $roleChoices = $doctorDuties = [];
            $roleReviews = MembershipReview::roles($roles, null, $doctorDuties, $roleChoices);
            $eligible = array_filter($roleChoices, static fn($choice) => $choice['extra']);
            $links = MembershipReview::links(array_column($data['users'], 'membership_id'));
            $events = MembershipReview::latest(array_column($data['users'], 'membership_id'));
            foreach ($data['users'] as $user) {
                $user->membership_revision = MembershipReview::of([
                    'id' => $user->membership_id, 'user_id' => $user->id, 'clinic_id' => $clinicId,
                    'role_id' => $user->assigned_role_id, 'status' => $user->membership_status,
                    'updated_at' => $user->membership_updated,
                ], $events[$user->membership_id] ?? 0, $links[$user->membership_id] ?? []);
                $user->activation_revision = MembershipReview::activation(
                    $user->membership_revision, $roleReviews[$user->assigned_role_id] ?? ''
                );
                $extras = $user->active && $user->membership_status === 'active' && isset($roleChoices[$user->role_id])
                    ? array_intersect_key($names, $links[$user->membership_id] ?? [], $eligible) : [];
                unset($extras[$user->role_id]);
                $user->role_name = implode(' · ', array_filter([
                    $names[$user->role_id] ?? $user->role_name, ...$extras,
                ]));
            }
            $data += [
                'roleReviews' => $roleReviews, 'doctorDuties' => $doctorDuties, 'roleChoices'=>$roleChoices,
                'multipleRoles'=>db_connect()->tableExists('clinic_membership_roles'),
                'title' => lang('UI.menuUserManagement'),
                'bookable' => array_fill_keys($bookable, true),
                'roles' => self::roleOptions($roles, $names),
                'departments' => $this->getDepartments(),
                'current_user' => $this->getCurrentUser(),
            ];

        } catch (\Exception $e) {
            log_message('error', 'USER_INDEX_FAILED');
            $data = [
                'title'=>lang('UI.menuUserManagement'), 'users'=>[], 'roles'=>[],
                'filters'=>['search'=>'', 'role'=>0, 'status'=>''], 'total_users'=>0, 'page'=>1, 'pages'=>1,
                'error'=>lang('Studio.listFailed'),
            ];
        }
        $query = array_filter($data['filters'] ?? [], static fn($value) => $value !== '' && $value !== 0);
        if (($data['page'] ?? 1) > 1) $query['page'] = (int) $data['page'];
        $path = $query ? 'users?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986) : 'users';
        $data['inClinic'] = $this->inClinic((int) $clinicId);
        $data['staffDirectory'] = DirectoryReturn::normalize($path, ['users']) ?? 'users';
        return $this->staffForm('index', 'users', $data);
    }

    private function staffForm(string $view, string $path, array $data): string
    {
        $retry = FormRetry::take(session(), $path, $this->request->getGet('retry'),
            review: static function (array $result) use ($view, $data): array {
                if ($view === 'create' || $view === 'index') {
                    return self::reviewCreateRole($result, $data['roleReviews'] ?? [], choices: $data['roleChoices'] ?? []);
                }
                if ($view === 'edit' && !RecordRevision::matches($result['reviewed'] ?? null, $data['edited_user']->membership_revision)) {
                    $result['draft'] = [];
                    $result['errors'] = [];
                    $result['roleChanged'] = true;
                    $result['error'] = lang('UserRole.membershipChanged');
                }
                if ($view === 'edit' && isset($result['reviewedRole'])) {
                    $role = $result['draft']['role'] ?? '';
                    $offers = $data['roleReviews'] ?? [];
                    if (isset($result['errors']['role'])) {
                        $result['draft']['role'] = '';
                    } elseif (!RecordRevision::matches($result['reviewedRole'], $offers[$role] ?? '')) {
                        $result['roleChanged'] = true;
                    }
                    foreach ($result['extraReviews'] ?? [] as $id=>$revision) {
                        if (empty($data['roleChoices'][$id]['extra']) || !RecordRevision::matches($revision, $offers[$id] ?? '')) {
                            $result['roleChanged'] = true;
                        }
                    }
                    if (!empty($result['roleChanged'])) {
                        $result['draft'] = [];
                        $result['error'] = lang('UserRole.membershipChanged');
                    } elseif (isset($result['extraReviews'])) {
                        $result['draft']['additional_roles'] = array_keys($result['extraReviews']);
                    }
                }
                if ($view === 'show' && ($result['doctorAction'] ?? null) !== 'grant'
                    && !RecordRevision::matches($result['reviewed'] ?? null, $data['viewed_user']->contact_revision)) {
                    $result['draft'] = [];
                    $result['errors'] = [];
                    $result['error'] = lang('CredentialForm.contactChanged');
                }
                return $result;
            });
        if ($view === 'show') $data['grantRetry'] = ($retry['doctorAction'] ?? '') === 'grant';
        if ($retry !== null) {
            $data['languageRetry'] = $retry['languageRetry'];
            if (isset($retry['return_to']) && has_permission('users','view')) {
                $data['return_to'] = $retry['return_to'];
            }
        }
        return FormRetry::render(session(), $retry, fn() => $this->view('users/'.$view, $data));
    }

    // Never pair an earlier selection with freshly loaded permissions. Keep it
    // cleared on subsequent language changes, even if the role changes back.
    private static function reviewCreateRole(array $retry, array $roleReviews, string $fields = 'draft', array $choices = []): array
    {
        $role = $retry[$fields]['role'] ?? '';
        $confirmed = !isset($retry['errors']['role'])
            && RecordRevision::matches($retry['reviewedRole'] ?? null, $roleReviews[$role] ?? '');
        if (isset($retry['extraReviews'])) {
            $retry[$fields]['additional_roles'] = [];
            foreach ($retry['extraReviews'] as $id=>$extra) {
                if (empty($choices[$id]['extra']) || !RecordRevision::matches($extra, $roleReviews[$id] ?? '')) {
                    $retry['roleChanged'] = true;
                    continue;
                }
                $retry[$fields]['additional_roles'][] = $id;
            }
        }
        if (!empty($retry['roleChanged']) || ($role !== '' && !$confirmed)) {
            $retry['roleChanged'] = true;
            $retry[$fields]['role'] = '';
            $retry['errors']['role'] = lang('UserRole.chooseRoleAgain');
        }
        return $retry;
    }

    private function retryStaff(string $path, array $fields, array $errors = [], ?string $error = null, ?string $reviewedRole = null)
    {
        $draft = FormRetry::fields($this->request, $fields);
        $target = $path;
        $back = $this->request->getPost('return_to');
        $return_to = is_string($back) && has_permission('users','view')
            ? DirectoryReturn::normalize($back, ['users']) : null;
        if ($path === 'users' && $return_to) $target = $return_to;
        $doctorAction = null;
        if (preg_match('~^users/[1-9][0-9]*$~D', $path)) {
            $target .= '?tab=profile';
            $doctorAction = $this->request->getPost('doctor_action');
        }
        $retry = compact('draft', 'errors', 'error', 'return_to');
        if ($reviewedRole !== null) {
            $retry['reviewedRole'] = $reviewedRole;
            $retry['extraReviews'] = $this->reviewedExtras();
        }
        if ($doctorAction === 'details' || str_ends_with($path, '/edit')) {
            $retry['reviewed'] = $this->reviewedRecordRevision();
        }
        if ($doctorAction !== null) $retry['doctorAction'] = $doctorAction;
        $token = FormRetry::issue(session(), $path, $retry);
        return redirect()->to(base_url($target.(str_contains($target, '?') ? '&' : '?').'retry='.$token));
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

        ['roles' => $rolesData, 'names' => $names] = $this->roleModel->staffRoleDirectory((int) $clinicId);

        $doctorOnly = $fromHours || $this->request->getGet('from') === 'doctors';
        $defaultRole = null;
        $doctorRetry = [];
        if ($doctorOnly) {
            $rolesData = array_filter($rolesData, static fn(array $role): bool =>
                \App\Services\ProviderDirectoryService::isDoctorRole((string) $role['slug'], (int) ($role['is_doctor'] ?? 0)));
        }
        $roleChoices = $doctorDuties = [];
        $roleReviews = MembershipReview::roles($rolesData, null, $doctorDuties, $roleChoices);
        if ($doctorOnly) {
            if ($bookingKey) {
                $bookingDraft = session()->getTempdata($bookingKey);
                if (isset($bookingDraft['doctorRetry'])) {
                    $doctorRetry = self::reviewCreateRole($bookingDraft['doctorRetry'], $roleReviews, 'input');
                    if ($doctorRetry !== $bookingDraft['doctorRetry']) {
                        $bookingDraft['doctorRetry'] = $doctorRetry;
                        session()->set($bookingKey, $bookingDraft);
                    }
                }
            } else {
                $path = $fromHours ? 'users/create?from=hours' : 'users/create?from=doctors';
                $retry = FormRetry::take(session(), $path, $this->request->getGet('retry'),
                    review: static fn(array $retry): array => self::reviewCreateRole($retry, $roleReviews));
                if ($retry !== null) {
                    $doctorRetry = ['input'=>$retry['draft']] + $retry;
                }
            }
            $standard = array_filter($rolesData, static fn(array $role): bool => $role['slug'] === 'doctor' && !empty($role['is_system']) && $role['clinic_id'] === null);
            if (!$doctorRetry && count($standard) === 1) {
                $defaultRole = reset($standard)['id'];
            }
        }
        $roles = array_column(self::roleOptions($rolesData, $names), 'name', 'id');
        
        $data = [
            'doctorOnly' => $doctorOnly,
            'title' => lang($doctorOnly ? 'DoctorScheduleSettings.addDoctor' : 'UserRole.createNewUser'),
            'fromHours' => $fromHours,
            'resumeBooking' => $booking,
            'doctorRetry' => $doctorRetry,
            'languageRetry' => $doctorRetry['languageRetry'] ?? null,
            'defaultRole' => $defaultRole,
            'roleReviews' => $roleReviews, 'doctorDuties' => $doctorDuties, 'roleChoices'=>$roleChoices,
            'multipleRoles'=>!$doctorOnly && db_connect()->tableExists('clinic_membership_roles'),
            'roles' => $roles,
            'departments' => $this->getDepartments(),
            'return_to' => $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['users']),
        ];

        // The doctor form reads only its own booking or doctor draft.
        return $doctorOnly ? $this->view('users/create', $data) : $this->staffForm('create', 'users/create', $data);
    }

    private function bookingSetupKey(mixed $token): ?string
    {
        return has_permission('users', 'create')
            ? BookingDraft::pendingKey($token, (int) $this->ionAuth->getUserId(), 'doctor')
            : null;
    }

    private const CONTACT_RULES = [
        'first_name' => ['label' => 'UserRole.firstName', 'rules' => 'required|string|min_length[2]|max_length[50]'],
        'last_name' => ['label' => 'UserRole.lastName', 'rules' => 'required|string|min_length[2]|max_length[50]'],
        'phone' => ['label' => 'UserRole.phone', 'rules' => 'permit_empty|string|min_length[10]|max_length[20]'],
    ];
    private const LOGIN_RULES = [
        'email' => ['label' => 'UserRole.email', 'rules' => 'required|string|valid_email|max_length[254]'],
        'password' => ['label' => 'UserRole.password', 'rules' => 'required|string|min_length[8]|max_length[255]'],
        'password_confirm' => ['label' => 'UserRole.confirmPassword', 'rules' => 'required|string|matches[password]'],
    ];

    public function store()
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if ($clinicId <= 0) {
            return redirect()->to('/clinic/select');
        }

        $currentUser = $this->getCurrentUser();
        if (!$currentUser || !$this->permissionService->hasPermission($currentUser->id, 'users', 'create')) {
            return redirect()->to(base_url('profile'))->with('error', lang('UserRole.membershipOperationDenied'));
        }

        $rules = self::CONTACT_RULES + [
            'role' => ['label' => 'UserRole.role', 'rules' => 'required|integer'],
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
        if (!$withoutLogin) $rules += self::LOGIN_RULES;
        if (!$this->validateCredentialForm($rules)) {
            return $this->retryCreate($doctorOnly, $bookingKey, 'errors', $this->validator->getErrors());
        }

        $roleId = (int) $this->request->getPost('role');
        $userData = [
            'doctor_only' => $doctorOnly,
            'role_revision' => $this->reviewedRole($roleId),
            'additional_roles' => $this->reviewedExtras(),
            'first_name' => (string) $this->request->getPost('first_name'),
            'last_name' => (string) $this->request->getPost('last_name'),
            'email' => (string) $this->request->getPost('email'),
            'password' => (string) $this->request->getPost('password'),
            'phone' => (string) ($this->request->getPost('phone') ?: ''),
            'department' => (string) ($this->request->getPost('department') ?: ''),
            'hire_date' => (string) ($this->request->getPost('hire_date') ?: ''),
        ];

        $membershipService = new ClinicMembershipService();
        $result = $membershipService->createMemberWithIdentity($clinicId, $userData, $roleId, (int) $currentUser->id, $withoutLogin);

        if (!$result['success']) {
            if (!empty($result['requires_review'])) {
                return $this->retryCreate($doctorOnly, $bookingKey, 'errors', ['role'=>lang('UserRole.chooseRoleAgain')]);
            }
            return $this->retryCreate($doctorOnly, $bookingKey, 'error', $result['message']);
        }

        if ($withoutLogin) {
            $result['message'] = lang('DoctorScheduleSettings.bookableNoLogin');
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
        if (!has_permission('users', 'view')) {
            return $this->redirectAfterWorkflow('profile', [], null, false)->with('success', $result['message']);
        }
        $returnTo = $this->workflowReturnTo(['users']) ?? 'users';
        return $this->redirectAfterWorkflow($returnTo, ['users'])->with('success', $result['message']);
    }

    private function retryCreate(bool $doctorOnly, ?string $bookingKey, string $type, array|string $error)
    {
        $errors = $type === 'errors' ? $error : [];
        $message = $type === 'error' ? $error : null;
        $fields = ['first_name', 'last_name', 'phone', 'role'];
        $roleId = filter_var($this->request->getPost('role'), FILTER_VALIDATE_INT);
        $revision = $roleId ? $this->reviewedRole($roleId) : '';
        $reviewedRole = preg_match('/^[a-f0-9]{64}$/D', $revision) ? $revision : '';
        if (!$doctorOnly) {
            array_push($fields, 'email', 'department', 'hire_date');
            $modal = $this->request->getPost('source_modal') === 'studio_users_create' && has_permission('users','view');
            if ($modal) $fields[] = 'source_modal';
            return $this->retryStaff($modal ? 'users' : 'users/create', $fields, $errors, $message, $reviewedRole);
        }
        if ($this->request->getPost('with_login') === '1') {
            array_push($fields, 'with_login', 'email');
        }
        if ($bookingKey) {
            $draft = session()->getTempdata($bookingKey);
            $draft['doctorRetry'] = ['input'=>FormRetry::fields($this->request, $fields), 'reviewedRole'=>$reviewedRole, $type=>$error];
            session()->set($bookingKey, $draft);
            return redirect()->to(base_url('users/create?from=hours&resume_booking=' . $this->request->getPost('resume_booking')));
        }
        $from = $this->request->getPost('from') === 'hours' ? 'hours' : 'doctors';
        return $this->retryStaff('users/create?from='.$from, $fields, $errors, $message, $reviewedRole);
    }

    private function visitReview(int $clinic, int $person, bool $profile): array
    {
        if (!has_permission('appointments', 'view') || (!has_permission('users', 'edit') && !has_permission('users', 'delete'))) {
            return [];
        }
        $data = ['refreshVisits'=>site_url('users/'.$person.($profile ? '?tab=profile' : '/edit')).'#assigned-visits'];
        try {
            $data['assignedVisits'] = (new \App\Services\ClinicDutyImpact(db_connect()))->visits($clinic, $person);
        } catch (\Throwable $e) {
            log_message('warning', 'STAFF_VISIT_REVIEW_UNAVAILABLE');
            $data['visitCheckFailed'] = true;
        }
        return $data;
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
        $user->contact_revision = UserModel::contactRevision((int) $clinicId, $user);

        // Get role strictly from clinic_users membership
        $membership = $this->clinicUserModel->withoutTenantScope()
            ->where('clinic_id', $clinicId)
            ->where('user_id', $id)
            ->first();
        $membershipStatus = $membership['status'] ?? ($user->membership_status ?? 'inactive');
        $user->membership_status = $membershipStatus;
        $links = $membership ? MembershipReview::links([$membership['id']])[$membership['id']] ?? [] : [];
        $user->additional_roles = array_keys($links);
        $user->membership_revision = $membership ? MembershipReview::of($membership, links: $links) : '';
        $user->is_globally_disabled = (int) ($user->active ?? 0) !== 1;
        $userRole = $this->membershipRole($membership, (int) $clinicId);
        $currentRoleId = (int) ($userRole['id'] ?? 0);
        ['roles' => $assignableRoles, 'names' => $names] = $this->roleModel->staffRoleDirectory((int) $clinicId);
        $access = $this->permissionService->tenantAccess((int)$id, (int)$clinicId);
        $user->display_roles = $userRole ? self::roleOptions([$userRole], $names) : [];
        $roleChoices = $doctorDuties = [];
        $roleReviews = MembershipReview::roles($assignableRoles, null, $doctorDuties, $roleChoices);
        if ($access) {
            foreach (array_intersect_key($names, $links, $access['slugs']) as $extra=>$name) {
                if ($extra !== $currentRoleId && !empty($roleChoices[$extra]['extra'])) {
                    $user->display_roles[] = ['id'=>$extra, 'name'=>$name];
                }
            }
        }
        $user->activation_revision = MembershipReview::activation($user->membership_revision, $roleReviews[$currentRoleId] ?? '');

        $currentUserData = $this->getUserDataForView();
        $currentLoggedInUser = $currentUserData['user'] ?? null;
        $isSelf = (int) $id === (int) ($currentLoggedInUser->id ?? 0);

        $teamAction = fn(string $action): bool => has_permission('finance', $action)
            && $this->permissionService->maySeeTeamEarnings((int)session('user_id'), $action);
        $canViewFinance = $teamAction('view');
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
            && $this->inClinic((int) $clinicId)) {
            $members = new ClinicMembershipService();
            $localDoctor = $members->localDoctor((int) $clinicId, (int) $id);
            $manageLogin = $localDoctor && has_permission('users','create')
                && (!$user->email || $user->active || $members->disabledHere((int) $clinicId, (int) $id));
        }
        $data = (!$isSelf && $membershipStatus === 'active' && ($workspace['tab'] ?? 'profile') === 'profile'
            ? $this->visitReview((int)$clinicId, (int)$id, true) : []) + [
            'localDoctor' => $localDoctor,
            'payrollContextBlocked' => $canViewFinance && !$this->inClinic((int) $clinicId),
            'manageLogin' => $manageLogin,
            'roleNames' => $names,
            'loginRole' => $names[$currentRoleId] ?? '',
            'workspace' => $workspace,
            'commissionMember' => $scheduleProvider && $canViewFinance && isset($membership['earning_basis'])
                && (new \App\Services\ProviderEarnings(\Config\Database::connect()))->enabled()
                && \App\Services\ProviderEarnings::authorized(new \App\Services\PermissionService(), (int)$this->ionAuth->getUserId())
                ? $membership : null,
            'schedule_provider' => $scheduleProvider,
            'title' => 'User Details',
            'viewed_user' => $user,
            'effectiveAccess'=>MembershipReview::labels($access['grants'] ?? [], $access['teamFinance'] ?? []),
            'viewed_user_roles' => $user->display_roles,
            'assignable_roles' => self::roleOptions($assignableRoles, $names),
            'roleReviews' => $roleReviews, 'doctorDuties' => $doctorDuties, 'roleChoices'=>$roleChoices,
            'multipleRoles'=>db_connect()->tableExists('clinic_membership_roles'),
            'departments' => $this->getDepartments(),
            'current_role_id' => $currentRoleId,
            'is_self' => $isSelf,
            'membership_status' => $membershipStatus,
            'rosterReturn' => $membershipStatus === 'inactive' && $user->email && !$user->active
                && $this->inClinic((int) $clinicId)
                && (new ClinicMembershipService())->canReturnWithoutLogin((int) $clinicId, (int) $id),
            'is_globally_disabled' => $user->is_globally_disabled,
            'teamFinance' => $canViewFinance,
            'canEditTeamFinance' => $canViewFinance && $teamAction('edit'),
            'canCreateSalary' => $canViewFinance && !empty($workspace['payroll']['employee'])
                && $teamAction('create'),
            'provider_finance_summary' => $canViewFinance ? $this->providerPayoutModel->getSummaryByProviderUserId((int) $clinicId, (int) $id) : [],
            'provider_payout_rows' => $canViewFinance ? $this->providerPayoutModel->getRowsByProviderUserId((int) $clinicId, (int) $id) : [],
            'provider_payment_rows' => $canViewFinance ? $this->providerPayoutPaymentModel->getRowsByProviderUserId((int) $clinicId, (int) $id) : [],
            'return_to' => $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['users', 'finance']),
        ];
        
        // Add current user data for view without overwriting the user being viewed
        $data['current_user'] = $currentLoggedInUser;

        return $this->staffForm('show', 'users/'.(int) $id, $data);
    }

    public function manageDoctor(int $id)
    {
        $action = $this->request->getPost('doctor_action');
        $rules = match ($action) {
            'details' => self::CONTACT_RULES,
            'grant' => self::LOGIN_RULES,
            default => [],
        };
        $back = site_url("users/$id?tab=profile");
        if ($rules && !$this->validateCredentialForm($rules)) {
            $fields = $action === 'grant' ? ['email'] : ['first_name','last_name','phone'];
            return $this->retryStaff('users/'.$id, $fields, $this->validator->getErrors());
        }
        $result = (new ClinicMembershipService())->manageDoctor(
            (int) session('active_clinic_id'), $id, (int) $this->ionAuth->getUserId(),
            is_string($action) ? $action : '', ['record_revision'=>$this->reviewedRecordRevision()] + $this->request->getPost()
        );
        return redirect()->to($back)->with($result['success'] ? 'success' : 'error', $result['message']);
    }

    public function commission(int $id)
    {
        $back = redirect()->to(site_url("users/$id?tab=finance"));
        try {
            (new \App\Services\ProviderEarnings(\Config\Database::connect()))->configure(
                (int)session('active_clinic_id'), $id, (int)$this->ionAuth->getUserId(), $this->request->getPost()
            );
            return $back->with('success',lang('Finance.basisSaved'));
        } catch (\Throwable $e) {
            log_message('warning','Commission update rejected: {type}', ['type'=>get_class($e)]);
            return $back->with('error',lang('Finance.basisChanged'));
        }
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
        $links = $membership ? MembershipReview::links([$membership['id']])[$membership['id']] ?? [] : [];
        $user->additional_roles = array_keys($links);
        $user->membership_revision = $membership ? MembershipReview::of($membership, links: $links) : '';
        $user->is_globally_disabled = (int) ($user->active ?? 0) !== 1;
        $userRole = $this->membershipRole($membership, (int) $clinicId);
        $currentRoleId = (int) ($userRole['id'] ?? 0);
        ['roles' => $rolesData, 'names' => $names] = $this->roleModel->staffRoleDirectory((int) $clinicId);
        $user->roles = $userRole ? [[
            'role_id' => $currentRoleId, 'role_name' => $names[$currentRoleId] ?? $userRole['name'], 'role_slug' => $userRole['slug'],
        ]] : [];
        $user->current_role_id = $currentRoleId;
        $roles = array_column(self::roleOptions($rolesData, $names), 'name', 'id');

        $roleChoices = $doctorDuties = [];
        $roleReviews = MembershipReview::roles($rolesData, null, $doctorDuties, $roleChoices);
        $user->activation_revision = MembershipReview::activation($user->membership_revision, $roleReviews[$currentRoleId] ?? '');
        $access = $this->permissionService->tenantAccess((int)$id, (int)$clinicId);
        $user->currentGrants = MembershipReview::labels($access['grants'] ?? [], $access['teamFinance'] ?? []);
        $data = ($membershipStatus === 'active' ? $this->visitReview((int)$clinicId, (int)$id, false) : []) + [
            'roleReviews' => $roleReviews, 'doctorDuties' => $doctorDuties, 'roleChoices'=>$roleChoices,
            'multipleRoles'=>db_connect()->tableExists('clinic_membership_roles'),
            'title' => 'Edit User',
            'credentiallessDoctor' => $user->email === null && $userRole
                && \App\Services\ProviderDirectoryService::isDoctorRole($userRole['slug'], (int) $userRole['is_doctor']),
            'edited_user' => $user, // Keep the target separate from the layout actor.
            'roles' => $roles,
            'departments' => $this->getDepartments(),
            'is_self' => false,
            'membership_status' => $membershipStatus,
            'rosterReturn' => $membershipStatus === 'inactive' && $user->email && !$user->active
                && $this->inClinic((int) $clinicId)
                && (new ClinicMembershipService())->canReturnWithoutLogin((int) $clinicId, (int) $id),
            'is_globally_disabled' => $user->is_globally_disabled,
            'return_to' => $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['users']),
        ];
        
        // Add current user data without conflicts
        $data['current_user'] = $currentUser;

        return $this->staffForm('edit', 'users/'.(int) $id.'/edit', $data);
    }

    /** A legacy scalar submission cannot silently remove an existing set. */
    private function reviewedExtras(): ?array
    {
        $ids = $this->request->getPost('additional_roles');
        if ($ids === null && $this->request->getPost('roles_complete') === null) return null;
        $ids ??= [];
        if (!is_array($ids) || !array_is_list($ids) || $this->request->getPost('roles_complete') !== '1') return [0=>''];
        $reviews = $this->request->getPost('role_reviews');
        $reviews = is_string($reviews) ? json_decode($reviews, true, 3) : null;
        $result = [];
        foreach ($ids as $id) {
            if (!is_string($id) || (string)(int)$id !== $id || (int)$id <= 0 || isset($result[$id])) return [0=>''];
            $result[$id] = is_string($reviews[$id] ?? null) ? $reviews[$id] : '';
        }
        return $result;
    }

    private function reviewedRole(int $id): string
    {
        return MembershipReview::selected($this->request->getPost('role_reviews'), $id);
    }

    public function update($id)
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if ($clinicId <= 0) {
            return redirect()->to('/clinic/select');
        }
        $edit = 'users/'.(int) $id.'/edit';
        // This endpoint owns one clinic-role intent. Global identity belongs to Profile/recovery.
        foreach (['first_name', 'last_name', 'email', 'phone', 'password', 'password_confirm', 'new_password', 'active', 'status'] as $field) {
            if ($this->request->getPost($field) !== null) {
                return $this->retryStaff($edit, [], error: lang('UserRole.identityManagedByOwner'));
            }
        }
        if (!$this->validate(['role' => 'required|is_natural_no_zero'])) {
            return $this->retryStaff($edit, ['role'], $this->validator->getErrors(), reviewedRole: '');
        }
        $membershipService = new ClinicMembershipService();
        $roleId = (int) $this->request->getPost('role');
        $result = $membershipService->replaceRole(
            $clinicId, (int) $id, $roleId, (int) ($this->getCurrentUser()->id ?? 0),
            $this->reviewedRecordRevision(), $this->reviewedRole($roleId), $this->reviewedExtras()
        );
        if (!$result['success']) {
            $errors = ($result['code'] ?? '') === 'invalid_role' ? ['role'=>$result['message']] : [];
            $review = !empty($result['requires_review']);
            return $this->retryStaff($edit, $review ? [] : ['role'], $errors, $errors ? null : $result['message'],
                $review ? null : $this->reviewedRole($roleId));
        }
        // The detail and list routes require a separate view grant.
        if (!has_permission('users', 'view')) {
            return $this->redirectAfterWorkflow('users/' . (int) $id . '/edit', [], null, false)
                ->with('success', $result['message']);
        }
        return $this->redirectAfterWorkflow('users/' . (int) $id, ['users'])->with('success', $result['message']);
    }

    private function membershipResponse(array $result)
    {
        $review = !empty($result['requires_review']);
        return $this->response->setStatusCode($result['success'] ? 200 : ($review ? 409 : 422))->setJSON([
            'success' => $result['success'],
            'message' => $result['message'],
            'requires_review' => $review,
        ]);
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
        $membershipService = new ClinicMembershipService();
        $result = $membershipService->removeMembership($clinicId, (int) $id, $currentUserId, $this->reviewedRecordRevision());

        if ($this->request->isAJAX()) {
            return $this->membershipResponse($result);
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
        $membershipService = new ClinicMembershipService();
        $result = $membershipService->updateStatus($clinicId, (int) $id, $newStatus, $currentUserId, $this->reviewedRecordRevision());

        if (!$result['success']) {
            return $this->membershipResponse($result);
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

        $roleId = filter_var($this->request->getPost('role_id'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 0;
        if ($roleId <= 0) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => lang('UserRole.membershipInvalidRole')]);
        }

        $currentUserId = (int) ($this->getCurrentUser()->id ?? 0);
        $membershipService = new ClinicMembershipService();
        $result = $membershipService->replaceRole($clinicId, (int) $id, $roleId, $currentUserId, $this->reviewedRecordRevision(), $this->reviewedRole($roleId), $this->reviewedExtras());

        if (!$result['success']) {
            return $this->membershipResponse($result);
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

    /** Keep the original role rows for the reviewed grants and doctor eligibility. */
    private static function roleOptions(array $roles, array $names): array
    {
        return array_map(static fn($role) => [
            'id' => $role['id'], 'name' => $names[$role['id']] ?? $role['name'],
        ], $roles);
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
            if (!$role) return [];
            $roles = [$role];
            $access = $this->permissionService->tenantAccess((int)$userId, $clinicId);
            foreach (array_slice(array_keys($access['slugs'] ?? []), 1) as $extra) {
                if ($row = $this->roleModel->findReadableRole($extra, $clinicId)) $roles[] = $row;
            }
            return $roles;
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
            
            return $this->permissionService->tenantGrants((int)$userId, (int)session('active_clinic_id'));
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
        $roleId = filter_var($this->request->getPost('role_id'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 0;
        $currentUserId = (int) ($this->getCurrentUser()->id ?? 0);

        $membershipService = new ClinicMembershipService();
        $result = $membershipService->replaceRole($clinicId, $userId, $roleId, $currentUserId, $this->reviewedRecordRevision(), $this->reviewedRole($roleId), $this->reviewedExtras());

        $status = $result['success'] ? 200 : (!empty($result['requires_review']) ? 409 : 422);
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

        $membershipService = new ClinicMembershipService();
        $result = $membershipService->removeMembership($clinicId, $userId, $currentUserId, $this->reviewedRecordRevision());

        $status = $result['success'] ? 200 : (!empty($result['requires_review']) ? 409 : 422);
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
