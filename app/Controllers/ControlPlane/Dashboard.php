<?php

namespace App\Controllers\ControlPlane;

use App\Controllers\BaseController;
use App\Models\ClinicSubscriptionModel;
use App\Models\ControlPlaneAuditModel;
use App\Models\FileAttachmentModel;
use App\Models\PlanModel;
use App\Models\PlanRequestModel;
use App\Models\UserModel;
use App\Services\ControlPlaneAuditService;
use App\Services\PlatformFollowUp;

class Dashboard extends BaseController
{
    protected $auditService;

    public function __construct()
    {
        $this->auditService = new ControlPlaneAuditService();
    }
    /**
     * Enforce Superadmin Global Mode check
     */
    private function ensureGlobalMode()
    {
        if (!session()->get('global_mode')) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Access Denied');
        }
    }

    public function index()
    {
        $this->ensureGlobalMode();

        $this->auditService->logEvent('surface_get', [
            'route' => '/controlplane/dashboard'
        ]);

        $clinicModel = new \App\Models\ClinicModel();
        $totalClinics = $clinicModel->countAllResults();
        $activeClinics = $clinicModel->where('status', 'active')->countAllResults();
        $subscriptionModel = (new ClinicSubscriptionModel())->withoutTenantScope();
        $nowUtc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $now = $nowUtc->format('Y-m-d H:i:s');
        $activeSubscriptionRows = $subscriptionModel->select('plan_id')
            ->where('status', 'active')
            ->groupStart()
                ->where('start_at IS NULL', null, false)
                ->orWhere('start_at <=', $now)
            ->groupEnd()
            ->groupStart()
                ->where('end_at IS NULL', null, false)
                ->orWhere('end_at >', $now)
            ->groupEnd()
            ->findAll();
        $planModel = new PlanModel();
        $activePlans = $planModel->where('status', 'active')->countAllResults();
        $userModel = new UserModel();
        $activeUsers = $userModel->where('active', 1)->countAllResults();
        $thirtyDaysThreshold = $nowUtc->modify('+30 days')->format('Y-m-d H:i:s');
        $expiringCount = (new ClinicSubscriptionModel())
            ->withoutTenantScope()
            ->where('status', 'active')
            ->groupStart()
                ->where('start_at IS NULL', null, false)
                ->orWhere('start_at <=', $now)
            ->groupEnd()
            ->where('end_at >', $now)
            ->where('end_at <=', $thirtyDaysThreshold)
            ->countAllResults();

        $planRequests = (new PlanRequestModel())->withoutTenantScope();
        $pendingRequests = $planRequests->where('status', 'pending')->countAllResults();
        $recentRequestsRaw = $planRequests->select('id,clinic_id,requested_plan_id,requested_duration,status')
            ->orderBy('created_at', 'DESC')->orderBy('id', 'DESC')->findAll(3);

        // Include retired plans that are still referenced. Keep every qualifying subscription.
        $planIds = array_unique(array_filter(array_merge(
            array_column($activeSubscriptionRows, 'plan_id'), array_column($recentRequestsRaw, 'requested_plan_id')
        )));
        $plans = $planIds ? array_column(
            $planModel->select('id,name,limits_json')->whereIn('id', array_values($planIds))->findAll(), null, 'id'
        ) : [];
        $prices = array_map([PlanModel::class, 'monthlyProjection'], $plans);
        $mrr = 0.0;
        $distribution = [];
        foreach ($activeSubscriptionRows as $row) {
            $id = (int) $row['plan_id'];
            if ($id < 1) continue;
            $distribution[$id] = ($distribution[$id] ?? 0) + 1;
            $mrr += $prices[$id] ?? 0.0;
        }
        ksort($distribution, SORT_NUMERIC);
        $planDistribution = [];
        foreach ($distribution as $id=>$total) {
            $planDistribution[] = [
                'label'=>$plans[$id]['name'] ?? (lang('Studio.planName') . ' #' . $id),
                'value'=>$total,
            ];
        }
        $requestClinicIds = array_values(array_unique(array_column($recentRequestsRaw, 'clinic_id')));
        $requestClinics = $requestClinicIds ? array_column(
            $clinicModel->select('id,name')->whereIn('id', $requestClinicIds)->findAll(), 'name', 'id'
        ) : [];
        $recentRequests = [];
        foreach ($recentRequestsRaw as $request) {
            $duration = $request['requested_duration'] ?? lang('Studio.unknown');
            $recentRequests[] = [
                'id'=>(int) $request['id'],
                'clinic_name'=>$requestClinics[$request['clinic_id']] ?? lang('UI.cpClinicFallback'),
                'summary'=>($plans[$request['requested_plan_id']]['name'] ?? lang('Studio.planName')) . ' · '
                    . (in_array($duration, ['monthly','yearly','lifetime'], true) ? lang('Studio.' . $duration) : $duration),
                'status'=>$request['status'] ?? 'pending',
            ];
        }

        $recentClinics = $clinicModel
            ->select('id, name, status, created_at')
            ->orderBy('created_at', 'DESC')
            ->limit(3)
            ->find();

        $auditModel = new ControlPlaneAuditModel();
        $startDate = date('Y-m-d 00:00:00', strtotime('-13 days'));
        $activityRows = $auditModel
            ->select('DATE(created_at) as day, COUNT(*) as total')
            ->where('created_at >=', $startDate)
            ->groupBy('DATE(created_at)')
            ->orderBy('DATE(created_at)', 'ASC')
            ->findAll();

        $activityTotals = [];
        foreach ($activityRows as $row) {
            $activityTotals[$row['day']] = (int) $row['total'];
        }

        $activitySeries = [];
        for ($i = 13; $i >= 0; $i--) {
            $day = date('Y-m-d', strtotime('-' . $i . ' days'));
            $activitySeries[] = [
                'day' => $day,
                'total' => $activityTotals[$day] ?? 0,
            ];
        }

        $clinicStatusRows = $clinicModel
            ->select('status, COUNT(*) as total')
            ->groupBy('status')
            ->findAll();
        $statusCounts = array_column($clinicStatusRows, 'total', 'status');

        $storageRows = (new FileAttachmentModel())
            ->withoutTenantScope()
            ->select('file_attachments.clinic_id, SUM(file_attachments.file_size) as total_size, clinics.name as clinic_name')
            ->join('clinics', 'clinics.id = file_attachments.clinic_id', 'left')
            ->groupBy('file_attachments.clinic_id')
            ->orderBy('total_size', 'DESC')
            ->findAll();
        $storageTotalBytes = 0;
        foreach ($storageRows as $row) {
            $storageTotalBytes += (int) ($row['total_size'] ?? 0);
        }
        $storageTop = array_slice($storageRows, 0, 5);

        $events7d = $auditModel->where('created_at >=', date('Y-m-d H:i:s', strtotime('-7 days')))->countAllResults();
        $events30d = $auditModel->where('created_at >=', date('Y-m-d H:i:s', strtotime('-30 days')))->countAllResults();
        $lastEvent = $auditModel->selectMax('created_at', 'last_event')->first();
        $lastEventAt = $lastEvent['last_event'] ?? null;

        $clinicGrowth = [];
        for ($i = 5; $i >= 0; $i--) {
            $monthStart = date('Y-m-01 00:00:00', strtotime('-' . $i . ' months'));
            $monthEnd = date('Y-m-t 23:59:59', strtotime('-' . $i . ' months'));
            $count = (new \App\Models\ClinicModel())
                ->where('created_at >=', $monthStart)
                ->where('created_at <=', $monthEnd)
                ->countAllResults();
            $clinicGrowth[] = [
                'label' => substr($monthStart, 0, 7),
                'value' => $count,
            ];
        }

        $data = (new PlatformFollowUp(db_connect()))->overview($nowUtc, $thirtyDaysThreshold) + [
            'title' => lang('Studio.platformOverview'),
            'global_mode' => true,
            'stats' => [
                'total_clinics' => $totalClinics,
                'active_clinics' => $activeClinics,
                'active_subscriptions' => count($activeSubscriptionRows),
                'active_plans' => $activePlans,
                'active_users' => $activeUsers,
                'expiring_subscriptions' => $expiringCount,
                'mrr' => $mrr,
                'pending_requests' => $pendingRequests,
                'storage_total_bytes' => $storageTotalBytes,
                'events_7d' => $events7d,
                'events_30d' => $events30d,
                'last_event_at' => $lastEventAt,
            ],
            'recent_clinics' => $recentClinics,
            'recent_plan_requests' => $recentRequests,
            'storage_top' => $storageTop,
            'chart_data' => [
                'activity_series' => $activitySeries,
                'plan_distribution' => $planDistribution,
                'clinic_growth' => $clinicGrowth,
                'status_breakdown' => [
                    'active' => (int) ($statusCounts['active'] ?? 0),
                    'suspended' => (int) ($statusCounts['suspended'] ?? 0),
                    'trial' => (int) ($statusCounts['trial'] ?? 0),
                ],
            ],
        ];

        return view('control_plane/dashboard', $data);
    }
}
