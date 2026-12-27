<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Exceptions\PageNotFoundException;
use App\Models\ClinicSubscriptionModel;

/**
 * Subscription Filter
 * 
 * Enforces subscription standing for tenant routes.
 * Must run AFTER TenantFilter.
 */
class SubscriptionFilter implements FilterInterface
{
    private static ?\WeakReference $request = null;
    private static int $archiveClinic = 0;
    private static array $notice = [];

    public static function readOnly(?int $clinic = null): bool
    {
        return self::$archiveClinic > 0 && ($clinic === null || $clinic === self::$archiveClinic)
            && self::$request?->get() === service('request');
    }

    public static function notice(): string
    {
        // The controller resolves the operator's locale after filters run.
        return self::$notice && self::$request?->get() === service('request') ? lang(...self::$notice) : '';
    }

    private static function archiveRoute(RequestInterface $request): bool
    {
        $router = service('router');
        $controller = ltrim($router->controllerName(), '\\');
        if (!str_starts_with($controller, 'App\\Controllers\\')) return false;
        $name = substr($controller, strlen('App\\Controllers\\'));
        $method = $router->methodName();
        // Registered routes enforce their own verbs, CSRF, feature and permission filters.
        // Several read-only registries and print actions require POST.
        if (!in_array(strtoupper($request->getMethod()), ['GET','HEAD','POST'], true)) return false;
        $allowed = match ($name) {
            // The toolbar changes the current session. The POST route can update clinic preferences.
            'Settings' => strtoupper($request->getMethod()) === 'GET' ? ['switchLanguage'] : [],
            'Profile' => strtoupper($request->getMethod()) === 'GET' ? ['index'] : [],
            'Dashboard' => ['index','getStats','getChartData'],
            'Patient' => ['index','show','search','getData','getStatistics','getPatientData','historyReference',
                'imaging','clinicalAlerts','odontogramVersions','quotation'],
            'Appointment' => ['index','show','print','calendar','filterVisits','getCalendarEvents','loadMoreAppointments'],
            'Examination' => ['index','show','print','getExaminationsData','getExaminationStats'],
            'Treatment' => ['index','show','print','getTreatmentsData','getTreatmentStats'],
            'TreatmentContracts' => ['show','print'],
            'Prescription' => ['index','show','print','getPrescriptionsData','getPrescriptionStats'],
            'Odontogram' => ['index','list','previewSvg','print','export','pdf','downloadPdf',
                'getPatientsData','getOdontogramData','getToothCondition'],
            'Inventory' => ['index','show','movements','getInventoryData','getUsageHistoryData','expired','lowStock',
                'usageHistory','usageDetails','usagePrint','showSupplier','getInventoryStats','getLowStockData'],
            'Finance' => ['index','show','getFinancesData','statements','printStatement','exportStatement','payables',
                'providerPayouts','transfers','export','generateInvoice','reports','getFinanceStats','getMonthlyRevenue','getProviderPayoutsData'],
            'InvoiceCorrections' => ['index','show'],
            'Reports' => ['index','getChartData','getDetailData','export'],
            'FileController' => ['inline','preview','download'],
            'ActivityLog' => ['index','api','export'],
            'Providers' => ['index','getData','getStatistics'],
            'Users' => ['index','show','getUserStats','getUserPermissionsAjax'],
            default => [],
        };
        return in_array($method, $allowed, true);
    }

    public function before(RequestInterface $request, $arguments = null)
    {
        self::$request = \WeakReference::create($request);
        self::$archiveClinic = 0;
        self::$notice = [];
        $session = service('session');
        $clinicId = $session->get('active_clinic_id');
        $userId = $session->get('user_id') ?: 'unauthenticated';

        // 1. Context Check (Forensic)
        if (!$clinicId) {
            log_message('error', "SUBSCRIPTION_CONTEXT_MISSING: user_id={$userId} clinic_id=null route=" . $request->getUri()->getPath() . " method=" . $request->getMethod());
            throw PageNotFoundException::forPageNotFound("Access Denied: Tenant context required.");
        }

        // 2. Standing Check
        $subModel = new ClinicSubscriptionModel();
        // Use withoutTenantScope to ensure we can see the subscription even if scoping is acting up
        $sub = $subModel->withoutTenantScope()->getCurrentSubscription((int)$clinicId);

        $standing = ClinicSubscriptionModel::evaluateStanding($sub);
        $isValid = $standing['is_valid'];
        $reason = $standing['reason'];

        if (ClinicSubscriptionModel::canReadExpired($sub, $standing)
            && !$session->get('global_mode') && !$session->get('is_impersonating') && $session->get('user_id')
            && self::archiveRoute($request)) {
            self::$archiveClinic = (int) $clinicId;
            self::$notice = ['UI.subscriptionReadOnly'];
            return null;
        }
        if ($isValid && isset($sub['end_at'])) {
            $deadline = $standing['until'] ?? ClinicSubscriptionModel::parseUtcTimestamp($sub['end_at']);
            if ($reason === 'GRACE' || $deadline <= time() + 30 * 86400) {
                self::$notice = [$reason === 'GRACE' ? 'UI.subscriptionGrace' : 'UI.subscriptionEnding',
                    [gmdate('Y-m-d H:i', $deadline)]];
            }
        }
        if (!$isValid) {
            log_message('error', "SUBSCRIPTION_STATE_BLOCK: clinic_id={$clinicId} user_id={$userId} status=" . ($sub['status'] ?? 'none') . " start_at=" . ($sub['start_at'] ?? 'null') . " end_at=" . ($sub['end_at'] ?? 'null') . " reason={$reason}");
            return AuthFilter::impersonationExitPage($request)
                ?? throw PageNotFoundException::forPageNotFound("Access Denied: Subscription required.");
        }

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        // Do nothing
    }
}
