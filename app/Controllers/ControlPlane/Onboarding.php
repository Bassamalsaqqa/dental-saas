<?php

namespace App\Controllers\ControlPlane;

use App\Controllers\BaseController;
use App\Libraries\PlatformFormResult;
use App\Libraries\PlatformSettingsReview;
use App\Models\SettingsModel;
use App\Models\PlanModel;
use App\Models\UserModel;
use App\Models\ClinicUserModel;
use App\Services\OnboardingService;
use App\Services\ControlPlaneAuditService;
use App\Services\PlatformAccountResult;

class Onboarding extends BaseController
{
    private const CREATE = 'controlplane/onboarding/clinic/create';

    protected $planModel;
    protected $onboardingService;
    protected $auditService;
    protected $userModel;

    public function __construct()
    {
        $this->planModel          = new PlanModel();
        $this->onboardingService  = new OnboardingService();
        $this->auditService       = new ControlPlaneAuditService();
        $this->userModel          = new UserModel();
    }

    /**
     * Enforce Superadmin Global Mode check
     */
    private function ensureGlobalMode()
    {
        if (session()->get('global_mode') !== true) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Access Denied');
        }
    }

    public function createClinic()
    {
        $this->ensureGlobalMode();

        $this->auditService->logEvent('surface_get', [
            'route' => '/controlplane/onboarding/clinic/create'
        ]);

        $retry = PlatformFormResult::take(session(), self::CREATE, $this->request->getGet('retry'));
        $errors = [];
        foreach ($retry['errors'] ?? [] as $field => [$label, $code]) {
            [$message, $param] = array_pad(explode(' ', $code, 2), 2, '');
            $errors[$field] = lang('CredentialForm.' . $message, ['field'=>lang($label), 'param'=>$param]);
        }
        $data = [
            'draft' => $retry['draft'] ?? [],
            'clinicDefaults' => (new SettingsModel())->withoutTenantScope()
                ->globalValues(['default_currency', 'default_timezone']) + PlatformSettingsReview::DEFAULTS['Defaults'],
            'errors' => $errors,
            'problem' => isset($retry['problem']) ? lang($retry['problem']) : null,
            'languageRetry' => $retry['languageRetry'] ?? null,
            'platformOutcome' => ['success'=>null],
            'title' => lang('Studio.platformCreateClinic'),
            'plans' => $this->planModel->select('id, name, limits_json, status, features_json')->where('status', 'active')
                ->orderBy('name')->orderBy('id')->findAll()
        ];

        return $this->view('control_plane/onboarding/create_clinic', $data);
    }

    public function processCreateClinic()
    {
        $this->ensureGlobalMode();

        $this->auditService->logEvent('onboarding_attempt', [
            'route'    => '/controlplane/onboarding/clinic/create',
            'metadata' => [
                'plan_id' => (int) $this->request->getPost('plan_id'),
            ],
        ]);

        $adminEmail = $this->request->getPost('admin_email');
        $existingUser = is_string($adminEmail) && $this->userModel->select('id')->where('email', trim($adminEmail))->first();

        $passwordRule = $existingUser ? 'permit_empty|string|min_length[8]' : 'required|string|min_length[8]';

        $rules = [
            'clinic_name' => ['label' => 'Studio.platformClinicName', 'rules' => 'required|min_length[3]|max_length[100]'],
            'admin_name' => ['label' => 'Studio.platformAdminName', 'rules' => 'required|min_length[3]|max_length[100]'],
            'admin_email' => ['label' => 'Studio.platformEmail', 'rules' => 'required|valid_email'],
            'admin_password' => ['label' => 'UserRole.password', 'rules' => $passwordRule],
            'default_currency' => ['label'=>'Studio.pcCurrency', 'rules'=>PlatformSettingsReview::CLINIC_RULES['default_currency']],
            'default_timezone' => ['label'=>'Studio.pcZone', 'rules'=>PlatformSettingsReview::CLINIC_RULES['default_timezone']],
            'plan_id' => ['label' => 'Studio.platformStartingPlan', 'rules' => 'required|integer'],
        ];

        // Older open forms have neither field. Never accept a partial pair.
        $legacy = $this->request->getPost('default_currency') === null && $this->request->getPost('default_timezone') === null;
        if ($legacy) unset($rules['default_currency'], $rules['default_timezone']);

        // Defer translation until display, including after a language switch. Never retain the failing value.
        foreach (array_keys($rules) as $field) {
            $rules[$field]['errors'] = [
                'required'=>'required', 'timezone'=>'invalid', 'in_list'=>'invalid', 'string'=>'invalid', 'integer'=>'invalid', 'valid_email'=>'validEmail',
                'min_length'=>'minLength {param}', 'max_length'=>'maxLength {param}',
            ];
        }
        if (!$this->validateCredentialForm($rules)) {
            $errors = $this->validator->getErrors();
            $this->auditService->logEvent('onboarding_fail', [
                'route'    => '/controlplane/onboarding/clinic/create',
                'metadata' => [
                    'reason_code'  => 'VALIDATION_FAILED',
                    'error_fields' => array_keys($errors),
                ],
            ]);
            $messages = [];
            foreach ($errors as $field => $code) {
                $messages[$field] = [$rules[$field]['label'], $code];
            }
            return $this->retryCreate($messages);
        }

        try {
            $planId = (int) $this->request->getPost('plan_id');
            $versions = $this->request->getPost('plan_versions');
            $versions = is_string($versions) ? json_decode($versions, true) : null;
            $dto = [
                'clinic_name'    => $this->request->getPost('clinic_name'),
                'admin_name'     => $this->request->getPost('admin_name'),
                'admin_email'    => $this->request->getPost('admin_email'),
                'admin_password' => $this->request->getPost('admin_password'),
                'reviewed_admin' => $this->request->getPost('reviewed_admin'),
                'plan_id'        => $planId,
                'clinic_defaults' => $legacy ? [] : [
                    'default_currency'=>$this->request->getPost('default_currency'),
                    'default_timezone'=>$this->request->getPost('default_timezone'),
                ],
                'reviewed_plan'  => is_array($versions) ? ($versions[$planId] ?? null) : null,
            ];

            $actorId  = session()->get('user_id');
            $clinicId = $this->onboardingService->createClinicWithAdmin($dto, $actorId);
        } catch (\Throwable $e) {
            $reasonCode = 'UNKNOWN_ERROR';
            if (preg_match('/^([A-Z_]+):/', $e->getMessage(), $matches)) {
                $reasonCode = $matches[1];
            }
            $this->auditService->logEvent('onboarding_fail', [
                'route'    => '/controlplane/onboarding/clinic/create',
                'metadata' => ['reason_code' => $reasonCode],
            ]);
            log_message('error', 'CONTROL_PLANE_ONBOARDING_FAILED');

            // Surface a user-safe message; never expose raw stack traces
            $key = match ($reasonCode) {
                'BOOTSTRAP_MISSING' => 'UI.onboardingMissingRole',
                'DEFAULTS_INVALID' => 'UI.onboardingInvalidDefaults',
                'PLAN_CHANGED' => 'Studio.planChanged',
                'INVALID_PLAN' => 'UI.onboardingInvalidPlan',
                'SUPERADMIN_FORBIDDEN' => 'UI.onboardingSuperadminForbidden',
                'USER_INACTIVE' => 'UI.onboardingUserInactive',
                'ACCOUNT_CHANGED' => 'UI.onboardingAccountChanged',
                'VALIDATION_FAILED' => 'UI.onboardingInvalidDetails',
                default => 'UI.onboardingFailed',
            };
            return $this->retryCreate(problem: $key);
        }

        return PlatformAccountResult::redirect("controlplane/clinics/$clinicId", true, 'UI.onboardingCreated');
    }

    private function retryCreate(array $errors = [], ?string $problem = null)
    {
        $draft = PlatformFormResult::fields($this->request, ['clinic_name', 'admin_name', 'admin_email', 'plan_id', 'default_currency', 'default_timezone']);
        // A changed or invalid plan needs a new selection from the current active plans.
        if (isset($errors['plan_id']) || in_array($problem, ['Studio.planChanged', 'UI.onboardingInvalidPlan'], true)) {
            unset($draft['plan_id']);
        }
        $token = PlatformFormResult::issue(session(), self::CREATE, compact('draft', 'errors', 'problem'));
        return redirect()->to(base_url(self::CREATE . '?retry=' . $token));
    }

    /**
     * Control-plane scoped email-availability check.
     *
     * Replaces /users/check-email which is tenant-plane only.
     * Protected by the `controlplane` filter (global_mode required).
     * Returns JSON compatible with the shared email_check_script component.
     */
    public function checkEmail()
    {
        $this->ensureGlobalMode();

        $value = $this->request->getGet('email') ?? $this->request->getPost('email');
        $email = is_string($value) ? trim($value) : '';
        $this->response->noCache();

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->response->setStatusCode(422)->setJSON(['error' => ['code' => 'invalid_email', 'message' => lang('Studio.checkEmailAddress')]]);
        }

        try {
            $user = $this->userModel->where('email', $email)->first();
            if (!$user) {
                return $this->response->setJSON(['exists' => false]);
            }

            $clinicUserModel = (new ClinicUserModel())->withoutTenantScope();
            $memberships = $clinicUserModel
                ->select('clinic_users.clinic_id, clinic_users.status AS membership_status, clinics.name AS clinic_name, clinics.status AS clinic_status')
                ->join('clinics', 'clinics.id = clinic_users.clinic_id', 'left')
                ->where('clinic_users.user_id', $user['id'])
                ->findAll();

            $membershipRows = [];
            foreach ($memberships as $membership) {
                $membershipRows[] = [
                    'clinic_id' => (int) ($membership['clinic_id'] ?? 0),
                    'clinic_name' => $membership['clinic_name'] ?? lang('Studio.emailUnknownClinic'),
                    'clinic_status' => $membership['clinic_status'] ?? 'unknown',
                    'membership_status' => $membership['membership_status'] ?? 'unknown',
                ];
            }

            return $this->response->setJSON([
                'exists' => true,
                'user_id' => (int) $user['id'],
                'issue' => $this->onboardingService->administratorIssue($user),
                'name' => trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')),
                'memberships' => $membershipRows,
                'in_current_clinic' => false,
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'CONTROL_PLANE_ONBOARDING_EMAIL_CHECK_FAILED');
            return $this->response->setStatusCode(503)->setJSON(['error' => ['code' => 'email_check_unavailable', 'message' => lang('UI.onboardingFailed')]]);
        }
    }
}
