<?php

namespace App\Controllers\ControlPlane;

use App\Controllers\BaseController;
use App\Models\ClinicModel;
use App\Models\ClinicSubscriptionModel;
use App\Models\PlanModel;
use App\Models\ControlPlaneInvoiceModel;
use App\Models\SettingsModel;
use App\Models\WhatsAppTenantPolicyModel;
use App\Services\ControlPlaneAuditService;
use App\Services\PlatformInvoiceOverview;
use App\Services\WhatsAppTemplateRegistryService;
use App\Services\WhatsAppPolicyEditor;
use App\Services\WhatsAppCallQuota;
use App\Libraries\WhatsAppNavigation;
use App\Services\ClinicAdminLifecycleService;
use App\Services\ControlPlaneSubscriptionService;
use App\Libraries\IonAuth;
use App\Libraries\RecordChanged;
use App\Libraries\PlatformFormResult;
use App\Services\PlatformAccountActions;
use App\Services\PlatformAccountResult;
use App\Services\PlatformDirectory;

class Clinics extends BaseController
{
    protected $auditService;
    protected $ionAuth;
    protected $subscriptionService;
    protected ?ControlPlaneInvoiceModel $invoiceModel = null;

    public function __construct()
    {
        $this->auditService = new ControlPlaneAuditService();
        $this->ionAuth = new IonAuth();
        $this->subscriptionService = new ControlPlaneSubscriptionService();
    }

    public function setSubscriptionService(ControlPlaneSubscriptionService $subscriptionService): void
    {
        $this->subscriptionService = $subscriptionService;
    }

    public function setAuditService(ControlPlaneAuditService $auditService): void
    {
        $this->auditService = $auditService;
        $this->subscriptionService = new ControlPlaneSubscriptionService(auditService: $auditService);
    }

    public function setInvoiceModel(ControlPlaneInvoiceModel $invoiceModel): void
    {
        $this->invoiceModel = $invoiceModel;
    }


    /**
     * GET /controlplane/clinics
     */
    public function index()
    {
        $this->auditService->logEvent('surface_get', [
            'route' => '/controlplane/clinics',
        ]);

        $request = service('request');
        $isPost = strtoupper($this->request->getMethod()) === 'POST';
        $statusFilter = strtolower(trim((string) ($request ? ($isPost ? $request->getPost('status') : $request->getGet('status')) : '')));
        $planFilter = (int) ($request ? ($isPost ? $request->getPost('plan_id') : $request->getGet('plan_id')) : 0);
        $search = trim((string) ($request ? ($isPost ? $request->getPost('q') : $request->getGet('q')) : ''));

        if ($isPost) {
            $this->auditService->logEvent('surface_get', [
                'route' => '/controlplane/clinics',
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
                : 'name';

            $clinicModel = new ClinicModel();
            $recordsTotal = $clinicModel->countAllResults();
            $statusInputs = [];
            $page = new PlatformDirectory($orderColumn, $orderDir, $start, $length);
            $pageRows = $this->buildClinicRows($statusFilter, $planFilter, $search, $statusInputs, $page);
            $reviews = $this->subscriptionService->directoryStatusReviews($statusInputs);
            foreach ($pageRows as $index => $row) {
                $pageRows[$index]['status_reviews'] = $reviews[$row['id']];
                $pageRows[$index]['subscription_summary'] = self::subscriptionSummary($statusInputs[$row['id']][1]);
            }

            return $this->response->setJSON([
                'draw' => $draw,
                'recordsTotal' => $recordsTotal,
                'recordsFiltered' => $page->filtered,
                'data' => $pageRows,
                'csrf_token' => csrf_hash(),
            ]);
        }

        $clinicModel = new ClinicModel();
        $planModel = new PlanModel();
        $totalClinics = $clinicModel->countAllResults();
        $activeClinics = (new ClinicModel())->where('status', 'active')->countAllResults();

        return view('control_plane/clinics', [
            'title' => lang('UI.cpClinics'),
            'stats' => [
                'total' => $totalClinics,
                'active' => $activeClinics,
            ],
            'filters' => [
                'status' => $statusFilter,
                'plan_id' => $planFilter,
                'q' => $search,
            ],
            'plans' => $planModel->select('id,name')->orderBy('name', 'ASC')->findAll(),
        ]);
    }

    private function buildClinicRows(string $statusFilter, int $planFilter, string $search,
        array &$statusInputs = [], ?PlatformDirectory $page = null): array
    {
        $clinicModel = new ClinicModel();
        $subscriptionModel = (new ClinicSubscriptionModel())->withoutTenantScope();
        $planModel = new PlanModel();

        $clinicQuery = $clinicModel;
        if (in_array($statusFilter, ['active', 'inactive', 'suspended'], true)) {
            $clinicQuery = $clinicQuery->where('clinics.status', $statusFilter);
        }
        if ($search !== '') {
            $literal = PlatformDirectory::literalSearch($search);
            $clinicQuery->groupStart()->like('clinics.name', $literal)->orLike('clinics.slug', $literal);
            if (ctype_digit($search)) {
                $clinicQuery->orWhere('clinics.id', (int) $search);
            }
            $clinicQuery->groupEnd();
        }

        $clinics = $page
            ? $page->clinics($clinicQuery->builder(), $planFilter, self::clinicSortKeys(...))
            : $clinicQuery->select('id,uuid,name,slug,status')->orderBy('created_at', 'DESC')->orderBy('id', 'DESC')->findAll(100);
        $rows = [];

        if (!$clinics) return [];
        $clinicIds = array_map(static fn($c) => (int) $c['id'], $clinics);
        $subscriptions = $subscriptionModel->select('updated_at,status AS stored_status')->normalizedForClinics($clinicIds);
        $planIds = array_unique(array_filter(array_column($subscriptions, 'plan_id')));
        $planMap = $planIds
            ? array_column($planModel->select('id,name,limits_json')->whereIn('id', $planIds)->findAll(), null, 'id')
            : [];
        $adminLifecycleService = new ClinicAdminLifecycleService();
        $adminsMap = $adminLifecycleService->getClinicAdministrators($clinicIds);

        foreach ($clinics as $clinic) {
            $subscription = $subscriptions[(int) $clinic['id']] ?? null;
            $planName = 'Unassigned';
            $mrr = 0.0;
            $planId = $subscription['plan_id'] ?? null;

            if ($planId && isset($planMap[$planId])) {
                $plan = $planMap[$planId];
                $planName = $plan['name'] ?? 'Unassigned';
                $mrr = PlanModel::monthlyProjection($plan);
            }

            if ($planFilter > 0 && (int) $planId !== $planFilter) {
                continue;
            }

            $statusInputs[(int) $clinic['id']] = [$clinic, $subscription];
            $rows[] = [
                'id' => $clinic['id'],
                'name' => $clinic['name'] ?? '',
                'slug' => $clinic['slug'] ?? '',
                'status' => $clinic['status'] ?? 'inactive',
                'can_impersonate' => self::canImpersonate($clinic, $subscription),
                'plan_name' => $planName,
                'has_plan' => isset($planMap[$planId]['name']),
                'mrr' => $mrr,
            ] + self::administratorFields($adminsMap[(int) $clinic['id']] ?? null);
        }

        return $rows;
    }

    private static function clinicSortKeys(array $batch, string $column): array
    {
        $ids = array_column($batch, 'id');
        $keys = [];
        if ($column === 'can_impersonate') {
            $terms = (new ClinicSubscriptionModel())->withoutTenantScope()->normalizedForClinics($ids);
            foreach ($batch as $clinic) {
                $keys[$clinic['id']] = self::canImpersonate($clinic, $terms[$clinic['id']] ?? null);
            }
        } else {
            $admins = (new ClinicAdminLifecycleService())->getClinicAdministrators($ids);
            foreach ($ids as $id) {
                $keys[$id] = self::administratorFields($admins[$id] ?? null)[$column];
            }
        }
        return $keys;
    }

    private static function administratorFields(?array $adminInfo): array
    {
        $adminEmail = $adminInfo && !empty($adminInfo['admin_email']) ? $adminInfo['admin_email'] : 'None';
        $adminState = $adminInfo['state'] ?? ClinicAdminLifecycleService::STATE_UNASSIGNED;
        $adminStateLabel = $adminInfo['state_label'] ?? 'Unassigned';
        $adminIsHealthy = (bool) ($adminInfo['is_healthy'] ?? false);
        return [
            'admin_email' => $adminEmail,
            'admin_name' => $adminInfo['admin_name'] ?? 'None',
            'admin_state' => $adminState,
            'admin_state_label' => $adminStateLabel,
            'admin_is_healthy' => $adminIsHealthy,
            'admin_is_designated' => (bool) ($adminInfo['is_designated'] ?? false),
            'admin_is_fallback' => (bool) ($adminInfo['is_fallback'] ?? false),
            'admin_source_label' => $adminInfo['source_label'] ?? 'Unassigned',
            'admin_designation_source' => $adminInfo['designation_source'] ?? 'none',
        ];
    }

    private static function canImpersonate(array $clinic, ?array $subscription): bool
    {
        return ($clinic['status'] ?? null) === 'active'
            && (int) ($clinic['id'] ?? 0) > 0
            && (int) ($subscription['clinic_id'] ?? 0) === (int) $clinic['id']
            && ClinicSubscriptionModel::evaluateStanding($subscription)['is_valid'];
    }

    private static function canReview(array $clinic, ?array $subscription): bool
    {
        if (($clinic['status'] ?? null) !== 'active' || (int) ($clinic['id'] ?? 0) < 1
            || (int) ($subscription['clinic_id'] ?? 0) !== (int) $clinic['id']) {
            return false;
        }
        $standing = ClinicSubscriptionModel::evaluateStanding($subscription);
        return $standing['is_valid'] || $standing['reason'] === 'EXPIRED';
    }

    /** Read-only platform diagnostics. This binding never grants a tenant session. */
    public function support(int $id)
    {
        $this->initPermissionService();
        $operator = (int) $this->ionAuth->getUserId();
        $action = $this->request->getPost('action');
        if (session('global_mode') !== true || !$this->ionAuth->loggedIn() || $operator < 1
            || !$this->permissionService->isSuperAdmin($operator)
            || !in_array($action, ['start', 'check', 'end'], true)) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $visit = session('platform_review');
        $token = $this->request->getPost('visit');
        if ($action !== 'start' && (!is_array($visit) || ($visit['operator'] ?? null) !== $operator
            || ($visit['clinic'] ?? null) !== $id || ($visit['expires'] ?? 0) <= time()
            || !is_string($token) || !hash_equals($visit['id'], $token))) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        if ($action === 'end') {
            $this->auditService->logEvent('clinic_support_end', ['metadata'=>[
                'clinic_id'=>$id, 'visit_id'=>hash('sha256', $visit['id']), 'purpose'=>$visit['purpose'],
            ]], true);
            session()->remove('platform_review');
            return redirect()->to('/controlplane/clinics/'.$id.'#clinic-access');
        }

        $clinic = (new ClinicModel())->find($id);
        $subscription = $clinic ? (new ClinicSubscriptionModel())->withoutTenantScope()->getCurrentSubscription($id) : null;
        if (!$clinic || !self::canReview($clinic, $subscription)) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        if ($action === 'start' && is_array($visit) && ($visit['operator'] ?? null) === $operator
            && ($visit['expires'] ?? 0) > time() && ($visit['purpose'] ?? '') === 'clinic_support') {
            if ($visit['clinic'] !== $id) {
                return redirect()->to('/controlplane/clinics/'.(int)$visit['clinic'].'#clinic-access');
            }
            $action = 'check';
        }
        if ($action === 'start') {
            $visit = \App\Libraries\ImpersonationVisit::create($operator, $id)
                + ['purpose'=>'clinic_support', 'expires'=>time() + 900];
        }
        $case = $this->request->getPost('case');
        if (is_string($case)) $case = \App\Services\SettingsService::normalizeToLatinDigits(trim($case));
        $query = (new \App\Models\NotificationModel())->withoutTenantScope()
            ->select('id, created_at, failure_reason')->where('clinic_id', $id)->where('status', 'failed');
        if ($case !== null && $case !== '') {
            if (!is_string($case) || !ctype_digit($case) || filter_var($case, FILTER_VALIDATE_INT) === false) {
                throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
            }
            $query->where('id', (int) $case);
        }
        $failures = [];
        foreach ($query->orderBy('id', 'DESC')->findAll(100) as $failure) {
            $cause = match ($failure['failure_reason'] ?? '') {
                'CHANNEL_NOT_READY_AT_DISPATCH', 'UNSUPPORTED_CHANNEL_AT_DISPATCH' => 'Channel',
                'NOTIFICATION_ATTEMPT_INSERT_FAILED', 'DISPATCH_RUNTIME_EXCEPTION' => 'Dispatch',
                default => 'Unknown',
            };
            $failures[] = ['id'=>$failure['id'], 'created_at'=>$failure['created_at'], 'cause'=>$cause];
        }
        $this->auditService->logEvent('clinic_support_'.$action, ['metadata'=>[
            'clinic_id'=>$id, 'visit_id'=>hash('sha256', $visit['id']), 'purpose'=>$visit['purpose'],
            'expires_at'=>gmdate('Y-m-d H:i:s', $visit['expires']), 'case_id'=>(int) $case ?: null,
            'results'=>count($failures), 'standing'=>ClinicSubscriptionModel::evaluateStanding($subscription)['reason'],
        ]], true);
        session()->set('platform_review', $visit);
        $title = lang('Studio.pcReviewSupport');
        return view('control_plane/support', compact('title', 'clinic', 'visit', 'failures', 'case') + ['global_mode'=>true]);
    }

    /**
     * POST /controlplane/impersonate
     */
    public function impersonate()
    {
        $this->initPermissionService();
        if (session()->get('global_mode') !== true || !$this->ionAuth->loggedIn()
            || !$this->permissionService->isSuperAdmin($this->ionAuth->getUserId())) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('Control Plane access required.');
        }

        // A directory or detail page may predate a suspension or a change in standing.
        $target = $this->request->getPost('clinic_id');
        $clinicId = is_string($target) || is_int($target)
            ? filter_var($target, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        $clinic = $clinicId ? (new ClinicModel())->find($clinicId) : null;
        $subscription = $clinic
            ? (new ClinicSubscriptionModel())->withoutTenantScope()->getNormalizedSubscription($clinicId)
            : null;
        if (!$clinic || !self::canImpersonate($clinic, $subscription)) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('Clinic not found.');
        }

        $visit = \App\Libraries\ImpersonationVisit::create((int) $this->ionAuth->getUserId(), $clinicId);
        $visit['return_detail'] = $this->request->getPost('return_detail') === '1';
        $this->auditService->logEvent('clinic_impersonate', [
            'route' => '/controlplane/impersonate',
            'method' => 'POST',
            'metadata' => ['clinic_id' => $clinicId, 'visit_id'=>hash('sha256', $visit['id'])],
        ], true);

        session()->remove('platform_review');
        session()->set([
            'global_mode' => false,
            'active_clinic_id' => $clinicId,
            'impersonated_clinic_id' => $clinicId,
            'is_impersonating' => true,
            'impersonation_visit' => $visit,
        ]);
        session()->remove('active_clinic_role_id');
        session()->regenerate(true);

        // The persistent banner names the clinic and provides the audited return action.
        return redirect()->to('/dashboard');
    }

    /**
     * GET /controlplane/clinics/{id}
     */
    public function show(int $id)
    {
        $this->auditService->logEvent('surface_get', [
            'route' => '/controlplane/clinics/' . $id,
        ]);

        $clinicModel = new ClinicModel();
        $planModel = new PlanModel();

        $clinic = $clinicModel->find($id);
        if (!$clinic) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('Clinic not found');
        }

        // Fetch Admin Info via Lifecycle Service
        $adminLifecycleService = new ClinicAdminLifecycleService();
        $adminInfo = $adminLifecycleService->getClinicAdministrator($id);
        $adminInfo['clinic_status'] = $clinic['status'];
        $eligibleAdminUsers = empty($adminInfo['account_missing']) ? $adminLifecycleService->getEligibleUsersForClinic($id) : [];
        $candidates = array_column($eligibleAdminUsers, 'membership', 'id');
        $accounts = array_column($eligibleAdminUsers, null, 'id');
        if (!empty($adminInfo['admin_user']['id'])) {
            $candidates[(int) $adminInfo['admin_user']['id']] = $adminInfo['membership'] ?? null;
            $accounts[(int) $adminInfo['admin_user']['id']] = $adminInfo['admin_user'];
        }
        $adminReviews = $candidates
            ? $adminLifecycleService->administratorReviews([$id => $adminInfo], [$id => $candidates], $accounts) : [];

        $adminUser = $adminInfo['admin_user'];
        $clinic['admin_email'] = $adminUser ? $adminUser['email'] : 'Unknown';
        $clinic['admin_name'] = $adminUser ? trim(($adminUser['first_name'] ?? '') . ' ' . ($adminUser['last_name'] ?? '')) : 'Unknown';

        $plans = $planModel->select('id,name')->where('status', 'active')->orderBy('name', 'ASC')->findAll();
        $review = $this->subscriptionService->replacementReview($id);
        $subscription = $review['current'];
        $planIds = array_column($review['replacements'] ?? [], 'plan_id');
        if (!empty($subscription['plan_id'])) {
            $planIds[] = $subscription['plan_id'];
        }
        $planNames = array_column($plans, 'name', 'id');
        $otherIds = array_diff(array_unique($planIds), array_keys($planNames));
        if ($otherIds) {
            $planNames += array_column($planModel->select('id,name')->whereIn('id', $otherIds)->findAll(), 'name', 'id');
        }
        $planName = ($planNames[$subscription['plan_id'] ?? 0] ?? '') ?: lang('Studio.platformNoPlan');

        $invoices = [];
        $invoiceStats = [];
        $invoiceDataAvailable = true;

        try {
            $invoiceModel = $this->invoiceModel ?? new ControlPlaneInvoiceModel();
            $invoices = $invoiceModel->getInvoicesWithClinic(['clinic_id'=>$id]);
            [$invoices, $invoiceStats] = PlatformInvoiceOverview::summarize($invoices, date('Y-m'), 5);
        } catch (\Throwable $e) {
            $invoiceDataAvailable = false;
            log_message('error', 'CONTROL_PLANE_CLINIC_INVOICES_FAILED');
        }

        $settingsModel = new SettingsModel();
        $clinicSettingsRows = $settingsModel->withoutTenantScope()
            ->select('setting_key, setting_value, setting_type')
            ->where('clinic_id', $id)
            ->whereIn('setting_key', ['clinic_name', 'clinic_phone', 'clinic_address'])
            ->findAll();
        $clinicSettings = [
            'clinic_name' => '',
            'clinic_phone' => '',
            'clinic_address' => '',
        ];
        foreach ($clinicSettingsRows as $row) {
            $key = (string) ($row['setting_key'] ?? '');
            if (!array_key_exists($key, $clinicSettings)) {
                continue;
            }
            $clinicSettings[$key] = (string) ($row['setting_value'] ?? '');
        }

        $waPolicyModel = new WhatsAppTenantPolicyModel();
        $waTemplateRegistry = new WhatsAppTemplateRegistryService();
        $waPolicy = $waPolicyModel->getByClinicForControlPlane($id) ?? [];
        $waGlobalConfig = $waTemplateRegistry->getGlobalConfig();
        $waEditor = WhatsAppPolicyEditor::forClinic($id, $waPolicy, $waGlobalConfig['trigger_toggles'] ?? []);
        $waOrigin = WhatsAppNavigation::origin(
            $this->request->getGet('from'), $this->request->getGet('q'), $this->request->getGet('page')
        );

        $staffCount = $doctorCount = null;
        try {
            $staffCount = (new \App\Services\ClinicMembershipService())->countActiveUsers($id);
            if ($clinic['status'] === 'active') {
                $doctorCount = count((new \App\Services\ProviderDirectoryService())->listForClinic($id));
            }
        } catch (\Throwable $e) {
            log_message('warning', 'CLINIC_ROSTER_COUNTS_UNAVAILABLE');
        }

        $statusOutcome = $this->clinicStatusOutcome($id);
        return view('control_plane/clinic_detail', [
            'clinic_status_reviews' => $this->subscriptionService->clinicStatusReview($clinic, $review),
            'subscription_summary' => self::subscriptionSummary($subscription),
            'languageRetry' => $statusOutcome['languageRetry'] ?? null,
            'title' => (string) ($clinic['name'] ?? lang('UI.cpClinicFallback')),
            'clinic' => $clinic,
            'staffCount'=>$staffCount, 'doctorCount'=>$doctorCount,
            'supportVisit' => ($visit = session('platform_review')) && ClinicAdminLifecycleService::supportMatches(
                $id, (int)session('user_id'), $visit['id'] ?? null) ? $visit : null,
            'can_review' => self::canReview($clinic, $subscription),
            'can_impersonate' => self::canImpersonate($clinic, $subscription),
            'admin_info' => $adminInfo,
            'platformOutcome' => $statusOutcome ?? $this->clinicSectionOutcome($id, $waOrigin, $subscription)
                ?? PlatformAccountResult::take("controlplane/clinics/$id", $this->request->getGet('result'), (int) ($adminUser['id'] ?? 0)),
            'adminPasswordReview' => $adminUser
                ? (new PlatformAccountActions($this->ionAuth, $this->auditService))->administrator($id, $adminInfo) : '',
            'eligible_admin_users' => $eligibleAdminUsers,
            'adminReviews' => $adminReviews[$id] ?? [],
            'subscription' => $subscription,
            'subscription_review' => $review,
            'subscription_plan_names' => $planNames,
            'plan_name' => $planName,
            'plans' => $plans,
            'invoices' => $invoices,
            'invoiceStats' => $invoiceStats,
            'invoice_data_available' => $invoiceDataAvailable,
            'clinic_settings_snapshot' => $clinicSettings,
            'wa_policy' => $waPolicy,
            'wa_editor' => $waEditor,
            'wa_templates' => $waGlobalConfig['trigger_templates'] ?? [],
            'wa_origin' => $waOrigin,
            'wa_verified' => $waPolicy && WhatsAppCallQuota::hasPolicy($waPolicy, new \DateTimeImmutable('now')),
        ]);
    }

    /**
     * POST /controlplane/clinics/{id}/subscription/start
     */
    public function startSubscription(int $id)
    {
        $clinicModel = new ClinicModel();
        $clinic = $clinicModel->find($id);
        if (!$clinic) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('Clinic not found');
        }

        $planId = ControlPlaneSubscriptionService::positiveId($this->request->getPost('plan_id'));
        $duration = $this->request->getPost('duration');
        // A replacement discards the current term. Leave absent and malformed choices invalid.
        $duration = is_string($duration) ? $duration : '';
        $actorUserId = (int) (session()->get('user_id') ?? 0);

        $result = $this->subscriptionService->startSubscription(
            $id,
            $planId,
            $duration,
            $actorUserId,
            '/controlplane/clinics/' . $id . '/subscription/start',
            $this->request->getPost('expected_subscription_review')
        );

        return $this->subscriptionResult($id, 'start', $result);
    }

    public function changeGrace(int $id)
    {
        return $this->subscriptionResult($id, 'grace', $this->subscriptionService->changeGrace(
            $id, (int) session('user_id'), $this->request->getPost()
        ));
    }

    /**
     * POST /controlplane/clinics/{id}/subscription/extend
     */
    public function extendSubscription(int $id)
    {
        $duration = (string) ($this->request->getPost('duration') ?? 'monthly');
        $expectedEndAt = $this->request->getPost('expected_end_at');
        $expectedUpdatedAt = $this->request->getPost('expected_updated_at');
        $actorUserId = (int) (session()->get('user_id') ?? 0);

        $result = $this->subscriptionService->extendSubscription(
            $id,
            $duration,
            $actorUserId,
            $expectedEndAt !== null ? (string) $expectedEndAt : null,
            $expectedUpdatedAt !== null ? (string) $expectedUpdatedAt : null,
            '/controlplane/clinics/' . $id . '/subscription/extend',
            ControlPlaneSubscriptionService::positiveId($this->request->getPost('expected_subscription_id')),
            $this->request->getPost('renew_today') === '1'
        );

        return $this->subscriptionResult($id, 'extend', $result);
    }

    /**
     * POST /controlplane/clinics/{id}/subscription/cancel
     */
    public function cancelSubscription(int $id)
    {
        $reason = $this->request->getPost('canceled_reason') ?: 'manual_cancel';
        $expectedUpdatedAt = $this->request->getPost('expected_updated_at');
        $actorUserId = (int) (session()->get('user_id') ?? 0);

        $result = $this->subscriptionService->cancelSubscription(
            $id,
            $actorUserId,
            (string) $reason,
            $expectedUpdatedAt !== null ? (string) $expectedUpdatedAt : null,
            '/controlplane/clinics/' . $id . '/subscription/cancel',
            ControlPlaneSubscriptionService::positiveId($this->request->getPost('expected_subscription_id'))
        );

        return $this->subscriptionResult($id, 'cancel', $result);
    }

    /**
     * POST /controlplane/clinics/{id}/subscription/update-dates
     */
    public function updateSubscriptionDates(int $id)
    {
        $startInput = trim((string) $this->request->getPost('start_at'));
        $endInput = trim((string) $this->request->getPost('end_at'));
        $expectedStartAt = $this->request->getPost('expected_start_at');
        $expectedEndAt = $this->request->getPost('expected_end_at');
        $expectedUpdatedAt = $this->request->getPost('expected_updated_at');
        $actorUserId = (int) (session()->get('user_id') ?? 0);

        // The new datetime-local controls display UTC. Older clients may send local or explicitly offset times.
        $zone = $this->request->getPost('time_basis') === 'UTC' ? 'UTC' : null;
        $startAt = $startInput !== '' ? $this->normalizeDateTime($startInput, $zone) : null;
        $endAt = $endInput !== '' ? $this->normalizeDateTime($endInput, $zone) : null;

        $invalidStart = $startInput !== '' && $startAt === null;
        $invalidEnd = $endInput !== '' && $endAt === null;
        $result = $invalidStart || $invalidEnd ? ['success'=>false, 'code'=>'invalid_dates']
            : $this->subscriptionService->updateSubscriptionDates(
                $id,
                $startAt,
                $endAt,
                $actorUserId,
                $expectedStartAt !== null ? (string) $expectedStartAt : null,
                $expectedEndAt !== null ? (string) $expectedEndAt : null,
                $expectedUpdatedAt !== null ? (string) $expectedUpdatedAt : null,
                '/controlplane/clinics/' . $id . '/subscription/update-dates',
                ControlPlaneSubscriptionService::positiveId($this->request->getPost('expected_subscription_id'))
            );

        if ($zone === 'UTC' && $result['code'] === 'invalid_dates') {
            $result['dateDraft'] = [
                'start_at'=>$invalidStart ? null : str_replace(' ', 'T', $startAt ?? ''),
                'end_at'=>$invalidEnd ? null : str_replace(' ', 'T', $endAt ?? ''),
                'review'=>PlatformFormResult::fields($this->request, [
                    'expected_subscription_id', 'expected_start_at', 'expected_end_at', 'expected_updated_at',
                ]),
            ];
        }
        return $this->subscriptionResult($id, 'dates', $result);
    }

    private function subscriptionResult(int $id, string $operation, array $result)
    {
        $path = "controlplane/clinics/$id";
        $success = $result['success'];
        $code = $result['code'];
        $label = $operation === 'start' && in_array($code, ['missing_concurrency_token', 'stale_state'], true)
            ? 'SubscriptionReview.retry' : 'UI.subscriptionCode_' . $code;
        $dateDraft = $result['dateDraft'] ?? null;
        $token = PlatformFormResult::issue(session(), "$path#clinic-subscription", compact('success', 'label', 'operation', 'dateDraft'));
        return redirect()->to(base_url("$path?section=subscription&result=$token") . '#clinic-subscription');
    }

    /** Keep feedback next to the reviewed form, including after a language switch. */
    private function clinicSectionOutcome(int $id, array $origin, ?array $subscription): ?array
    {
        $section = $this->request->getGet('section');
        $token = $this->request->getGet('result');
        if ($token === null || !in_array($section, ['subscription', 'whatsapp'], true)) return null;

        $path = $section === 'whatsapp' ? WhatsAppNavigation::clinic($id, $origin) : "controlplane/clinics/$id#clinic-subscription";
        try {
            $result = PlatformFormResult::take(session(), $path, $token, true, static function (array $result) use ($subscription): array {
                // Never pair an earlier draft with replacement or concurrently edited dates.
                $draft = $result['dateDraft'] ?? null;
                if ($draft !== null && $draft['review'] !== [
                    'expected_subscription_id'=>(string)($subscription['id'] ?? ''),
                    'expected_start_at'=>$subscription['start_at'] ?? '__NULL__',
                    'expected_end_at'=>$subscription['end_at'] ?? '__NULL__',
                    'expected_updated_at'=>$subscription['updated_at'] ?? '__NULL__',
                ]) {
                    $result['dateDraft'] = null;
                    $result['label'] = 'UI.subscriptionCode_stale_state';
                }
                return $result;
            });
        } catch (\CodeIgniter\Exceptions\PageNotFoundException) {
            $result = ['success'=>false, 'label'=>'Studio.commandUnknown'];
        }
        // Suppress the layout's session flash. Only the matching partial renders the notice.
        return [
            'success'=>null, 'token'=>$result['languageRetry'] ?? null,
            'section'=>$section, 'saved'=>$result['success'], 'message'=>lang($result['label']),
            'dateDraft'=>$result['dateDraft'] ?? null,
            'retryOperation'=>$result['success'] ? null : ($result['operation'] ?? null),
        ];
    }

    private static function subscriptionSummary(?array $subscription): string
    {
        if (!$subscription) return lang('Studio.pcMissingSubscription');
        $term = ClinicSubscriptionModel::evaluateStanding($subscription);
        if (isset($term['until'])) return lang('UI.subscriptionGrace', [gmdate('Y-m-d H:i', $term['until'])]);
        return lang('Studio.pcSubscription') . ' #' . (int) $subscription['id'] . ' · '
            . lang('Studio.pcState_' . $subscription['status']);
    }

    public function terminate(int $id)
    {
        return $this->changeClinicStatus($id, 'terminate');
    }

    public function suspend(int $id)
    {
        return $this->changeClinicStatus($id, 'suspend');
    }

    public function reactivate(int $id)
    {
        return $this->changeClinicStatus($id, 'reactivate');
    }

    private function changeClinicStatus(int $id, string $action)
    {
        $actor = (int) session()->get('user_id');
        $review = $this->request->getPost('expected_clinic_review');
        $result = match ($action) {
            'terminate' => $this->subscriptionService->terminateClinic($id, $actor, $review),
            'suspend' => $this->subscriptionService->suspendClinic($id, $actor, $review),
            'reactivate' => $this->subscriptionService->reactivateClinic($id, $actor, $review),
        };
        if ($result['code'] === 'not_found') {
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => false, 'message' => lang('UI.clinicNotFound')]);
            }
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('Clinic not found');
        }
        $success = $result['success'];
        $label = match ($result['code']) {
            'suspended', 'reactivated', 'terminated' => 'ClinicStatus.' . $result['code'],
            'stale_state' => 'ClinicStatus.changed',
            'authority_changed' => 'UI.subscriptionCode_authority_changed',
            default => 'ClinicStatus.unconfirmed',
        };
        $path = "controlplane/clinics/$id";
        if ($this->request->isAJAX() && !$success) {
            return $this->response->setStatusCode(409)->setJSON([
                'success' => false, 'message' => lang($label, [$id]), 'csrf_token' => csrf_hash(),
            ]);
        }
        $token = PlatformFormResult::issue(session(), "status/$path", compact('success', 'label'));
        if ($this->request->isAJAX()) {
            return $this->response->setJSON(['success' => true, 'message' => lang($label, [$id]), 'result' => $token]);
        }
        return redirect()->to(base_url("$path?retry=$token"));
    }

    private function clinicStatusOutcome(int $id): ?array
    {
        $token = $this->request->getGet('retry');
        if ($token === null) return null;
        try {
            $result = PlatformFormResult::take(session(), "status/controlplane/clinics/$id", $token);
        } catch (\CodeIgniter\Exceptions\PageNotFoundException) {
            return ['success'=>null, 'error'=>lang('ClinicStatus.unavailable')];
        }
        $message = lang($result['label'], [$id]);
        return [
            'success' => $result['success'] ? $message : null,
            'error' => $result['success'] ? null : $message,
            'languageRetry' => $result['languageRetry'],
        ];
    }

    /**
     * POST /controlplane/clinics/{id}/delete
     */
    public function delete(int $id)
    {
        $clinicModel = new ClinicModel();
        $clinic = $clinicModel->find($id);
        if (!$clinic) {
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => false, 'message' => 'Clinic not found.']);
            }
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('Clinic not found');
        }

        // Source-only containment: do not remove memberships, subscriptions or history.
        if ($this->request->isAJAX()) {
            return $this->response->setStatusCode(409)->setJSON(['success' => false, 'message' => lang('IonAuth.clinic_delete_history_protected')]);
        }
        return redirect()->back()->with('error', lang('IonAuth.clinic_delete_history_protected'));
    }

    /**
     * POST /controlplane/clinics/{id}/reset-admin-password
     */
    public function resetAdminPassword(int $id)
    {
        $clinicModel = new ClinicModel();
        $clinic = $clinicModel->find($id);
        if (!$clinic) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('Clinic not found');
        }

        $path = "controlplane/clinics/$id";
        $reviewed = ControlPlaneSubscriptionService::positiveId($this->request->getPost('expected_admin_id'));
        $password = $this->request->getPost('password');
        try {
            if (!$reviewed) throw new RecordChanged();
            if (!is_string($password) || strlen($password) < 8) {
                return PlatformAccountResult::redirect($path, false, 'Studio.pcPasswordLength', administrator: $reviewed);
            }
            $actions = new PlatformAccountActions($this->ionAuth, $this->auditService);
            $saved = $actions->apply($reviewed, $this->request->getPost('account_review'), $password,
                clinic: $id, expectedEmail: $this->request->getPost('expected_email'));
        } catch (RecordChanged $error) {
            return PlatformAccountResult::redirect($path, false, 'PlatformAccount.administrator');
        }
        if (!$saved) {
            return PlatformAccountResult::redirect($path, false, 'Studio.pcPasswordFailed', administrator: $reviewed);
        }
        return PlatformAccountResult::redirect($path, true, 'Studio.pcPasswordDone', [$saved['email']], $reviewed);
    }

    /**
     * POST /controlplane/clinics/{id}/admin/assign
     */
    public function assignAdmin(int $id)
    {
        return $this->changeAdministrator($id, 'assign');
    }

    public function replaceAdmin(int $id)
    {
        return $this->changeAdministrator($id, 'replace');
    }

    public function restoreAdmin(int $id)
    {
        return $this->changeAdministrator($id, 'restore');
    }

    private function changeAdministrator(int $id, string $action)
    {
        if (!(new ClinicModel())->find($id)) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('Clinic not found');
        }
        $user = ControlPlaneSubscriptionService::positiveId($this->request->getPost('user_id'));
        $finish = static fn($outcome) => PlatformAccountResult::administratorChange(
            "controlplane/clinics/$id", $id, $user, $outcome
        );
        if (!$user) return $finish($action === 'restore' ? 'UI.clinicAdminErrorTargetMismatch' : 'UI.clinicAdminSelectUser');
        $operator = (int) session('user_id');
        if (!$operator) return $finish('UI.operatorIdentityRequired');
        $service = new ClinicAdminLifecycleService();
        if ($action === 'restore') {
            $expected = ControlPlaneSubscriptionService::positiveId($this->request->getPost('expected_designated_admin_id'));
            if (!$expected) return $finish('UI.clinicAdminErrorExpectedAdminRequired');
            $visit = $this->request->getPost('support_visit');
            if ($visit !== null && !ClinicAdminLifecycleService::supportMatches($id, $operator, $visit)) {
                return $finish('UI.clinicRestartSupport');
            }
            $result = $service->restoreAdministrator($id, $user, $operator, 'Restored via control plane UI',
                $expected, revision: $this->reviewedRecordRevision(), supportVisit: $visit);
            if (in_array($result['code'], ['subscription_inactive', 'plan_quota_exceeded'], true)) {
                throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
            }
            return $finish($result);
        }

        $raw = $this->request->getPost('candidate_reviews');
        $reviews = is_string($raw) ? json_decode($raw, true, 3) : null;
        $revision = is_array($reviews) && is_string($reviews[$user] ?? null) ? $reviews[$user] : '';
        if ($action === 'assign') {
            return $finish($service->assignAdministrator($id, $user, $operator, 'Assigned via control plane UI',
                revision: $revision));
        }
        $expected = ControlPlaneSubscriptionService::positiveId($this->request->getPost('expected_admin_id'));
        if (!$expected) return $finish('UI.clinicAdminErrorExpectedAdminRequired');
        $choice = $this->request->getPost('previous_admin_action');
        if (!in_array($choice, ['demote_to_staff', 'keep_role', 'deactivate_membership'], true)) {
            return $finish('UI.clinicAdminErrorInvalidPreviousAdminAction');
        }
        return $finish($service->replaceAdministrator($id, $user, $operator, $choice, 'Replaced via control plane UI',
            $expected, revision: $revision));
    }

    private function resolveEndAt(string $duration, ?string $startAt): string|false|null
    {
        return ClinicSubscriptionModel::resolveEndAt($duration, $startAt);
    }

    private function normalizeDateTime(?string $input, ?string $displayTimezone = null): ?string
    {
        return $this->subscriptionService->normalizeDateTime($input, $displayTimezone);
    }
}
