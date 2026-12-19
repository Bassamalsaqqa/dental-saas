<?php

namespace App\Controllers\ControlPlane;

use App\Controllers\BaseController;
use App\Models\ClinicModel;
use App\Models\ClinicUserModel;
use App\Models\ClinicSubscriptionModel;
use App\Models\PlanModel;
use App\Models\ControlPlaneInvoiceModel;
use App\Models\SettingsModel;
use App\Models\WhatsAppTenantPolicyModel;
use App\Services\ControlPlaneAuditService;
use App\Services\PlanGuard;
use App\Services\ProviderCurrencySummary;
use App\Services\WhatsAppTemplateRegistryService;
use App\Services\WhatsAppTriggerCatalog;
use App\Services\ClinicAdminLifecycleService;
use App\Services\ControlPlaneSubscriptionService;
use App\Libraries\IonAuth;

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
            $rows = $this->buildClinicRows($statusFilter, $planFilter, $search);

            if ($orderColumn !== '') {
                usort($rows, function ($a, $b) use ($orderColumn, $orderDir) {
                    $aVal = $a[$orderColumn] ?? '';
                    $bVal = $b[$orderColumn] ?? '';

                    if ($orderColumn === 'mrr') {
                        $aVal = (float) $aVal;
                        $bVal = (float) $bVal;
                    }

                    if ($aVal === $bVal) {
                        return 0;
                    }

                    $result = $aVal < $bVal ? -1 : 1;
                    return $orderDir === 'asc' ? $result : -$result;
                });
            }

            $recordsFiltered = count($rows);
            $pageRows = array_slice($rows, $start, $length);

            return $this->response->setJSON([
                'draw' => $draw,
                'recordsTotal' => $recordsTotal,
                'recordsFiltered' => $recordsFiltered,
                'data' => $pageRows,
                'csrf_token' => csrf_hash(),
            ]);
        }

        $clinicModel = new ClinicModel();
        $planModel = new PlanModel();
        $totalClinics = $clinicModel->countAllResults();
        $activeClinics = (new ClinicModel())->where('status', 'active')->countAllResults();
        $filteredCount = count($this->buildClinicRows($statusFilter, $planFilter, $search));

        return view('control_plane/clinics', [
            'title' => 'Clinics',
            'stats' => [
                'total' => $totalClinics,
                'active' => $activeClinics,
                'filtered' => $filteredCount,
            ],
            'filters' => [
                'status' => $statusFilter,
                'plan_id' => $planFilter,
                'q' => $search,
            ],
            'plans' => $planModel->orderBy('name', 'ASC')->findAll(),
        ]);
    }

    private function buildClinicRows(string $statusFilter, int $planFilter, string $search): array
    {
        $clinicModel = new ClinicModel();
        $subscriptionModel = (new ClinicSubscriptionModel())->withoutTenantScope();
        $planModel = new PlanModel();
        $clinicUserModel = (new ClinicUserModel())->withoutTenantScope();

        $planRows = $planModel->findAll();
        $planMap = [];
        foreach ($planRows as $plan) {
            $planMap[$plan['id']] = $plan;
        }

        $clinicQuery = $clinicModel->orderBy('created_at', 'DESC');
        if (in_array($statusFilter, ['active', 'inactive', 'suspended'], true)) {
            $clinicQuery = $clinicQuery->where('status', $statusFilter);
        }
        if ($search !== '') {
            if (ctype_digit($search)) {
                $clinicQuery = $clinicQuery->groupStart()
                    ->where('id', (int) $search)
                    ->orLike('name', $search)
                    ->orLike('slug', $search)
                    ->groupEnd();
            } else {
                $clinicQuery = $clinicQuery->groupStart()
                    ->like('name', $search)
                    ->orLike('slug', $search)
                    ->groupEnd();
            }
        }

        $clinics = $clinicQuery->findAll();
        $rows = [];

        $clinicIds = array_map(static fn($c) => (int) $c['id'], $clinics);
        $adminLifecycleService = new ClinicAdminLifecycleService();
        $adminsMap = $adminLifecycleService->getClinicAdministrators($clinicIds);

        foreach ($clinics as $clinic) {
            $subscription = $subscriptionModel->getNormalizedSubscription((int) $clinic['id']);
            $planName = 'Unassigned';
            $mrr = 0.0;
            $planId = $subscription['plan_id'] ?? null;

            if ($planId && isset($planMap[$planId])) {
                $plan = $planMap[$planId];
                $planName = $plan['name'] ?? 'Unassigned';
                $limits = json_decode($plan['limits_json'] ?? '{}', true) ?? [];
                $price = (float) ($limits['price'] ?? 0);
                $duration = $limits['duration'] ?? 'monthly';
                if ($duration === 'yearly' && $price > 0) {
                    $mrr = $price / 12;
                } elseif ($duration === 'monthly') {
                    $mrr = $price;
                }
            }

            if ($planFilter > 0 && (int) $planId !== $planFilter) {
                continue;
            }

            $adminInfo = $adminsMap[(int) $clinic['id']] ?? null;
            $adminEmail = $adminInfo && !empty($adminInfo['admin_email']) ? $adminInfo['admin_email'] : 'None';
            $adminState = $adminInfo['state'] ?? ClinicAdminLifecycleService::STATE_UNASSIGNED;
            $adminStateLabel = $adminInfo['state_label'] ?? 'Unassigned';
            $adminIsHealthy = (bool) ($adminInfo['is_healthy'] ?? false);

            $rows[] = [
                'id' => $clinic['id'],
                'name' => $clinic['name'] ?? '',
                'slug' => $clinic['slug'] ?? '',
                'status' => $clinic['status'] ?? 'inactive',
                'can_impersonate' => self::canImpersonate($clinic, $subscription),
                'plan_name' => $planName,
                'mrr' => $mrr,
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

        return $rows;
    }

    private static function canImpersonate(array $clinic, ?array $subscription): bool
    {
        return ($clinic['status'] ?? null) === 'active'
            && (int) ($clinic['id'] ?? 0) > 0
            && (int) ($subscription['clinic_id'] ?? 0) === (int) $clinic['id']
            && ClinicSubscriptionModel::evaluateStanding($subscription)['is_valid'];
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

        session()->set([
            'global_mode' => false,
            'active_clinic_id' => $clinicId,
            'impersonated_clinic_id' => $clinicId,
            'is_impersonating' => true,
        ]);
        session()->remove('active_clinic_role_id');
        session()->regenerate(true);

        $this->auditService->logEvent('clinic_impersonate', [
            'route' => '/controlplane/impersonate',
            'method' => 'POST',
            'metadata' => ['clinic_id' => $clinicId],
        ]);

        return redirect()->to('/dashboard')->with('success', lang('Studio.impersonationStarted', ['clinic' => (string) ($clinic['name'] ?? lang('TenantMisc.clinic'))]));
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
        $subscriptionModel = (new ClinicSubscriptionModel())->withoutTenantScope();
        $planModel = new PlanModel();
        $clinicUserModel = (new ClinicUserModel())->withoutTenantScope();

        $clinic = $clinicModel->find($id);
        if (!$clinic) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('Clinic not found');
        }

        // Fetch Admin Info via Lifecycle Service
        $adminLifecycleService = new ClinicAdminLifecycleService();
        $adminInfo = $adminLifecycleService->getClinicAdministrator($id);
        $eligibleAdminUsers = $adminLifecycleService->getEligibleUsersForClinic($id);

        $adminUser = $adminInfo['admin_user'];
        $clinic['admin_email'] = $adminUser ? $adminUser['email'] : 'Unknown';
        $clinic['admin_name'] = $adminUser ? trim(($adminUser['first_name'] ?? '') . ' ' . ($adminUser['last_name'] ?? '')) : 'Unknown';

        $subscription = $subscriptionModel->getNormalizedSubscription((int) $clinic['id']);
        $planName = 'Unassigned';
        if ($subscription && !empty($subscription['plan_id'])) {
            $plan = $planModel->find($subscription['plan_id']);
            if (!empty($plan['name'])) {
                $planName = $plan['name'];
            }
        }

        $invoices = [];
        $invoiceStats = [];
        $invoiceDataAvailable = true;

        try {
            $invoiceModel = $this->invoiceModel ?? new ControlPlaneInvoiceModel();
            $invoices = $invoiceModel->where('clinic_id', $id)
                ->orderBy('issue_date', 'DESC')
                ->findAll() ?: [];

            [$invoices, $invoiceStats] = self::invoiceOverview($invoices, date('Y-m'));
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
        $waTriggerCatalog = new WhatsAppTriggerCatalog();
        $waTemplateRegistry = new WhatsAppTemplateRegistryService();
        $waPolicy = $waPolicyModel->getByClinicForControlPlane($id) ?? [];
        $waPolicyToggles = $waPolicy['trigger_toggles_json'] ?? [];
        if (is_string($waPolicyToggles)) {
            $waPolicyToggles = json_decode($waPolicyToggles, true);
        }
        $waPolicyToggles = is_array($waPolicyToggles) ? array_merge($waTriggerCatalog->defaultTriggerToggles(), $waPolicyToggles) : $waTriggerCatalog->defaultTriggerToggles();
        $waFeatureEnabled = (new PlanGuard())->isFeatureEnabled($id, 'notifications.whatsapp.enabled', false);
        $waGlobalConfig = $waTemplateRegistry->getGlobalConfig();

        return view('control_plane/clinic_detail', [
            'title' => 'Clinic Overview',
            'clinic' => $clinic,
            'can_impersonate' => self::canImpersonate($clinic, $subscription),
            'admin_info' => $adminInfo,
            'eligible_admin_users' => $eligibleAdminUsers,
            'subscription' => $subscription,
            'plan_name' => $planName,
            'plans' => $planModel->where('status', 'active')->orderBy('name', 'ASC')->findAll(),
            'invoices' => $invoices,
            'invoiceStats' => $invoiceStats,
            'invoice_data_available' => $invoiceDataAvailable,
            'clinic_settings_snapshot' => $clinicSettings,
            'wa_policy' => $waPolicy,
            'wa_policy_toggles' => $waPolicyToggles,
            'wa_trigger_catalog' => $waTriggerCatalog->all(),
            'wa_global_templates' => $waGlobalConfig,
            'wa_feature_enabled' => $waFeatureEnabled,
        ]);
    }

    /**
     * Keep the five most recent invoices for display, but summarize the full clinic history.
     * The paid projection is based on issue month, not the date a payment was received.
     */
    private static function invoiceOverview(array $invoices, string $month): array
    {
        $latest = [];
        $stats = ['by_currency' => [], 'unknown_currency' => 0, 'overdue' => 0];
        foreach ($invoices as $invoice) {
            $unit = ProviderCurrencySummary::currency($invoice['currency'] ?? null);
            $status = $invoice['status'] ?? '';

            // control_plane_invoices.total_amount is signed DECIMAL(14,2). Keep sums exact.
            if (!preg_match('/^(-?)([0-9]{1,12})(?:\.([0-9]{1,2}))?$/D', (string) ($invoice['total_amount'] ?? ''), $parts)) {
                throw new \UnexpectedValueException('Invalid platform invoice amount.');
            }
            $cents = (int) $parts[2] * 100 + (int) str_pad($parts[3] ?? '', 2, '0');
            if ($parts[1] === '-') {
                $cents = -$cents;
            }
            if (count($latest) < 5) {
                $invoice['display_currency'] = $unit;
                $invoice['total_cents'] = $cents;
                $latest[] = $invoice;
            }
            if ($status === 'overdue') {
                ++$stats['overdue'];
            }
            if ($unit === 'UNKNOWN') {
                // Two invoices with missing units need not share a currency.
                ++$stats['unknown_currency'];
                continue;
            }

            $stats['by_currency'][$unit] ??= ['outstanding' => 0, 'revenue_month' => 0];
            if ($status === 'paid' && !str_starts_with($invoice['issue_date'] ?? '', $month)) {
                continue;
            }
            $metric = $status === 'paid' ? 'revenue_month' : 'outstanding';
            $sum = $stats['by_currency'][$unit][$metric] + $cents;
            if (!is_int($sum)) {
                throw new \OverflowException('Platform invoice total exceeds integer precision.');
            }
            $stats['by_currency'][$unit][$metric] = $sum;
        }

        return [$latest, $stats];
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

        $planId = (int) $this->request->getPost('plan_id');
        $duration = $this->request->getPost('duration');
        // A replacement discards the current term. Leave absent and malformed choices invalid.
        $duration = is_string($duration) ? $duration : '';
        $actorUserId = (int) (session()->get('user_id') ?? 0);

        $result = $this->subscriptionService->startSubscription(
            $id,
            $planId,
            $duration,
            $actorUserId,
            '/controlplane/clinics/' . $id . '/subscription/start'
        );

        if (!$result['success']) {
            return redirect()->back()->with('error', $this->formatLocalizedMessage($result['code'], 'Failed to start subscription.'));
        }

        return redirect()->to(base_url('controlplane/clinics/' . $id))->with('success', $this->formatLocalizedMessage('started', 'Subscription started.'));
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
            ControlPlaneSubscriptionService::positiveId($this->request->getPost('expected_subscription_id'))
        );

        if (!$result['success']) {
            return redirect()->back()->with('error', $this->formatLocalizedMessage($result['code'], 'Failed to extend subscription.'));
        }

        return redirect()->to(base_url('controlplane/clinics/' . $id))->with('success', $this->formatLocalizedMessage('extended', 'Subscription extended.'));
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

        if (!$result['success']) {
            return redirect()->back()->with('error', $this->formatLocalizedMessage($result['code'], 'Failed to cancel subscription.'));
        }

        return redirect()->to(base_url('controlplane/clinics/' . $id))->with('success', $this->formatLocalizedMessage('canceled', 'Subscription canceled.'));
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

        $startAt = $startInput !== '' ? $this->normalizeDateTime($startInput) : null;
        $endAt = $endInput !== '' ? $this->normalizeDateTime($endInput) : null;

        if ($startInput !== '' && $startAt === null) {
            return redirect()->back()->with('error', $this->formatLocalizedMessage('invalid_dates', 'Invalid start date.'));
        }
        if ($endInput !== '' && $endAt === null) {
            return redirect()->back()->with('error', $this->formatLocalizedMessage('invalid_dates', 'Invalid end date.'));
        }

        $result = $this->subscriptionService->updateSubscriptionDates(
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

        if (!$result['success']) {
            return redirect()->back()->with('error', $this->formatLocalizedMessage($result['code'], 'Failed to update subscription dates.'));
        }

        return redirect()->to(base_url('controlplane/clinics/' . $id))->with('success', $this->formatLocalizedMessage('dates_updated', 'Subscription dates updated.'));
    }

    private function formatLocalizedMessage(string $code, string $defaultFallback): string
    {
        $langKey = 'UI.subscriptionCode_' . $code;
        $locale = $this->request ? $this->request->getLocale() : (service('request') ? service('request')->getLocale() : null);
        $translated = lang($langKey, [], $locale);
        return ($translated !== $langKey && !empty($translated)) ? $translated : $defaultFallback;
    }

    /**
     * POST /controlplane/clinics/{id}/terminate
     */
    public function terminate(int $id)
    {
        $clinicModel = new ClinicModel();
        $clinic = $clinicModel->find($id);
        if (!$clinic) {
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => false, 'message' => 'Clinic not found.']);
            }
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('Clinic not found');
        }

        $result = $this->subscriptionService->terminateClinic($id, (int) session()->get('user_id'));
        if (!$result['success']) {
            $message = $this->formatLocalizedMessage($result['code'], 'Clinic termination could not be confirmed.');
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => false, 'message' => $message]);
            }
            return redirect()->back()->with('error', $message);
        }

        if ($this->request->isAJAX()) {
            return $this->response->setJSON(['success' => true, 'message' => 'Clinic terminated successfully.']);
        }
        return redirect()->to(base_url('controlplane/clinics/' . $id))->with('success', 'Clinic terminated.');
    }

    /**
     * POST /controlplane/clinics/{id}/suspend
     */
    public function suspend(int $id)
    {
        return $this->changeSuspension($id, true);
    }

    public function reactivate(int $id)
    {
        return $this->changeSuspension($id, false);
    }

    private function changeSuspension(int $id, bool $suspend)
    {
        $actor = (int) session()->get('user_id');
        $result = $suspend
            ? $this->subscriptionService->suspendClinic($id, $actor)
            : $this->subscriptionService->reactivateClinic($id, $actor);
        if ($result['code'] === 'not_found') {
            if ($this->request->isAJAX()) {
                return $this->response->setJSON(['success' => false, 'message' => lang('UI.clinicNotFound')]);
            }
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('Clinic not found');
        }
        $message = $result['success']
            ? lang($suspend ? 'UI.clinicSuspended' : 'UI.clinicReactivated')
            : $this->formatLocalizedMessage($result['code'], lang('UI.subscriptionCode_system_error'));
        if ($this->request->isAJAX()) {
            return $this->response->setJSON(['success' => $result['success'], 'message' => $message]);
        }
        return $result['success']
            ? redirect()->to(base_url('controlplane/clinics/' . $id))->with('success', $message)
            : redirect()->back()->with('error', $message);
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

        $password = (string) $this->request->getPost('password');
        if (strlen($password) < 8) {
            return redirect()->back()->with('error', 'Password must be at least 8 characters long.');
        }

        // Find Admin User via Lifecycle Service
        $lifecycleService = new ClinicAdminLifecycleService();
        $adminInfo = $lifecycleService->getClinicAdministrator($id);
        $adminUser = $adminInfo['admin_user'];

        if (!$adminUser) {
            return redirect()->back()->with('error', 'No admin user found for this clinic.');
        }

        // Update Password
        if ($this->ionAuth->update($adminUser['id'], ['password' => $password])) {
            $this->auditService->logEvent('admin_password_reset', [
                'route' => '/controlplane/clinics/' . $id . '/reset-admin-password',
                'method' => 'POST',
                'metadata' => [
                    'clinic_id' => $id, 
                    'admin_user_id' => $adminUser['id'],
                    'admin_email' => $adminUser['email']
                ],
            ]);
            return redirect()->back()->with('success', "Password reset for {$adminUser['email']}.");
        } else {
            return redirect()->back()->with('error', 'Failed to reset password.');
        }
    }

    /**
     * POST /controlplane/clinics/{id}/admin/assign
     */
    public function assignAdmin(int $id)
    {
        $clinicModel = new ClinicModel();
        $clinic = $clinicModel->find($id);
        if (!$clinic) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('Clinic not found');
        }

        $userId = (int) $this->request->getPost('user_id');
        if ($userId <= 0) {
            return redirect()->back()->with('error', lang('UI.clinicAdminSelectUser'));
        }

        $operatorId = (int) (session()->get('user_id') ?? 0);
        if ($operatorId <= 0) {
            return redirect()->back()->with('error', lang('UI.operatorIdentityRequired'));
        }

        $lifecycleService = new ClinicAdminLifecycleService();
        $result = $lifecycleService->assignAdministrator($id, $userId, $operatorId, reason: 'Assigned via control plane UI');

        $msg = $lifecycleService->formatLocalizedMessage($result, ['clinic' => $clinic['name'] ?? '']);
        if ($result['success']) {
            return redirect()->to(base_url('controlplane/clinics/' . $id))->with('success', $msg);
        }

        return redirect()->back()->with('error', $msg);
    }

    /**
     * POST /controlplane/clinics/{id}/admin/replace
     */
    public function replaceAdmin(int $id)
    {
        $clinicModel = new ClinicModel();
        $clinic = $clinicModel->find($id);
        if (!$clinic) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('Clinic not found');
        }

        $newUserId = (int) $this->request->getPost('user_id');
        if ($newUserId <= 0) {
            return redirect()->back()->with('error', lang('UI.clinicAdminSelectUser'));
        }

        $expectedAdminIdRaw = $this->request->getPost('expected_admin_id');
        if ($expectedAdminIdRaw === null || !is_numeric($expectedAdminIdRaw) || (int) $expectedAdminIdRaw <= 0) {
            return redirect()->back()->with('error', lang('UI.clinicAdminErrorExpectedAdminRequired'));
        }
        $expectedAdminUserId = (int) $expectedAdminIdRaw;

        // Strict allowlist for previous admin action: no silent defaulting (Round 2 Finding 2)
        $previousAdminAction = (string) $this->request->getPost('previous_admin_action');
        if (!in_array($previousAdminAction, ['demote_to_staff', 'keep_role', 'deactivate_membership'], true)) {
            return redirect()->back()->with('error', lang('UI.clinicAdminErrorInvalidPreviousAdminAction'));
        }

        $operatorId = (int) (session()->get('user_id') ?? 0);
        if ($operatorId <= 0) {
            return redirect()->back()->with('error', lang('UI.operatorIdentityRequired'));
        }

        $lifecycleService = new ClinicAdminLifecycleService();
        $result = $lifecycleService->replaceAdministrator(
            $id,
            $newUserId,
            $operatorId,
            $previousAdminAction,
            reason: 'Replaced via control plane UI',
            expectedCurrentAdminUserId: $expectedAdminUserId
        );

        $msg = $lifecycleService->formatLocalizedMessage($result, ['clinic' => $clinic['name'] ?? '']);
        if ($result['success']) {
            return redirect()->to(base_url('controlplane/clinics/' . $id))->with('success', $msg);
        }

        return redirect()->back()->with('error', $msg);
    }

    /**
     * POST /controlplane/clinics/{id}/admin/restore
     */
    public function restoreAdmin(int $id)
    {
        $clinicModel = new ClinicModel();
        $clinic = $clinicModel->find($id);
        if (!$clinic) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('Clinic not found');
        }

        $userId = (int) $this->request->getPost('user_id');
        $lifecycleService = new ClinicAdminLifecycleService();

        if ($userId <= 0) {
            $currentAdmin = $lifecycleService->getClinicAdministrator($id);
            $userId = (int) ($currentAdmin['admin_user']['id'] ?? 0);
        }

        if ($userId <= 0) {
            return redirect()->back()->with('error', lang('UI.clinicAdminErrorTargetMismatch'));
        }

        $operatorId = (int) (session()->get('user_id') ?? 0);
        if ($operatorId <= 0) {
            return redirect()->back()->with('error', lang('UI.operatorIdentityRequired'));
        }

        $expectedDesignatedIdRaw = $this->request->getPost('expected_designated_admin_id');
        if ($expectedDesignatedIdRaw === null || !is_numeric($expectedDesignatedIdRaw) || (int) $expectedDesignatedIdRaw <= 0) {
            return redirect()->back()->with('error', lang('UI.clinicAdminErrorExpectedAdminRequired'));
        }
        $expectedDesignatedAdminUserId = (int) $expectedDesignatedIdRaw;

        $result = $lifecycleService->restoreAdministrator(
            $id,
            $userId,
            $operatorId,
            reason: 'Restored via control plane UI',
            expectedDesignatedAdminUserId: $expectedDesignatedAdminUserId
        );
        if (in_array($result['code'], ['subscription_inactive', 'plan_quota_exceeded'], true)) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        $msg = $lifecycleService->formatLocalizedMessage($result, ['clinic' => $clinic['name'] ?? '']);
        if ($result['success']) {
            return redirect()->to(base_url('controlplane/clinics/' . $id))->with('success', $msg);
        }

        return redirect()->back()->with('error', $msg);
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
