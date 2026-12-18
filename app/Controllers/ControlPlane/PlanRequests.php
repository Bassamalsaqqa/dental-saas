<?php

namespace App\Controllers\ControlPlane;

use App\Controllers\BaseController;
use App\Models\ClinicModel;
use App\Models\PlanModel;
use App\Models\PlanRequestModel;
use App\Services\ControlPlaneAuditService;
use App\Services\ControlPlaneSubscriptionService;

class PlanRequests extends BaseController
{
    protected $auditService;
    protected $subscriptionService;

    public function __construct()
    {
        $this->auditService = new ControlPlaneAuditService();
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

    /**
     * GET /controlplane/plan-requests
     */
    public function index()
    {
        if (session()->get('global_mode') !== true) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $this->auditService->logEvent('surface_get', [
            'route' => '/controlplane/plan-requests',
        ]);

        $request = service('request');
        $statusFilter = strtolower(trim((string) ($request ? $request->getGet('request_status') : '')));
        $search = trim((string) ($request ? $request->getGet('request_q') : ''));

        $planRequestModel = (new PlanRequestModel())->withoutTenantScope();
        $clinicModel = new ClinicModel();
        $planModel = new PlanModel();

        $requestQuery = $planRequestModel
            ->select('plan_requests.*, clinics.name as clinic_name, requested_plan.name as requested_plan_name, current_plan.name as current_plan_name')
            ->join('clinics', 'clinics.id = plan_requests.clinic_id', 'left')
            ->join('plans as requested_plan', 'requested_plan.id = plan_requests.requested_plan_id', 'left')
            ->join('plans as current_plan', 'current_plan.id = plan_requests.current_plan_id', 'left')
            ->orderBy('plan_requests.created_at', 'DESC');

        if (in_array($statusFilter, ['pending', 'approved', 'rejected'], true)) {
            $requestQuery = $requestQuery->where('plan_requests.status', $statusFilter);
        }
        if ($search !== '') {
            $requestQuery = $requestQuery->groupStart()
                ->like('clinics.name', $search)
                ->orLike('requested_plan.name', $search)
                ->orLike('current_plan.name', $search)
                ->groupEnd();
        }

        $requests = $requestQuery->findAll();
        $totalRequests = $planRequestModel->countAllResults();
        $pendingRequests = (new PlanRequestModel())->withoutTenantScope()->where('status', 'pending')->countAllResults();
        $approvedRequests = (new PlanRequestModel())->withoutTenantScope()->where('status', 'approved')->countAllResults();
        $rejectedRequests = (new PlanRequestModel())->withoutTenantScope()->where('status', 'rejected')->countAllResults();

        return view('control_plane/plan_requests', [
            'title' => 'Plan Requests',
            'planRequests' => $requests,
            'requestClinics' => $clinicModel->orderBy('name', 'ASC')->findAll(),
            'requestPlans' => $planModel->where('status', 'active')->orderBy('name', 'ASC')->findAll(),
            'requestStats' => [
                'total' => $totalRequests,
                'pending' => $pendingRequests,
                'approved' => $approvedRequests,
                'rejected' => $rejectedRequests,
                'filtered' => count($requests),
            ],
            'requestFilters' => [
                'status' => $statusFilter,
                'q' => $search,
            ],
        ]);
    }

    /**
     * POST /controlplane/plan-requests
     */
    public function store()
    {
        return $this->outcome($this->subscriptionService->createPlanRequest(
            $this->request->getPost('clinic_id'),
            $this->request->getPost('requested_plan_id'),
            $this->request->getPost('requested_duration') ?? 'monthly'
        ));
    }

    public function approve(int $id)
    {
        $duration = $this->request->getPost('expected_requested_duration');
        return $this->outcome($this->subscriptionService->approvePlanRequest(
            $id,
            ControlPlaneSubscriptionService::positiveId(session()->get('user_id')),
            ControlPlaneSubscriptionService::positiveId($this->request->getPost('expected_requested_plan_id')),
            is_string($duration) ? $duration : null,
            '/controlplane/plan-requests/' . $id . '/approve'
        ));
    }

    public function reject(int $id)
    {
        return $this->outcome($this->subscriptionService->rejectPlanRequest($id, $this->request->getPost('decision_reason')));
    }

    public function delete(int $id)
    {
        return $this->outcome($this->subscriptionService->deletePlanRequest($id), 'controlplane/plan-requests');
    }

    private function outcome(array $result, string $path = 'controlplane/plans')
    {
        return redirect()->to(base_url($path))->with(
            $result['success'] ? 'success' : 'error',
            $this->formatLocalizedMessage($result['code'], lang('UI.subscriptionCode_system_error'))
        );
    }

    private function formatLocalizedMessage(string $code, string $defaultFallback): string
    {
        $langKey = 'UI.subscriptionCode_' . $code;
        $locale = $this->request ? $this->request->getLocale() : (service('request') ? service('request')->getLocale() : null);
        $translated = lang($langKey, [], $locale);
        return ($translated !== $langKey && !empty($translated)) ? $translated : $defaultFallback;
    }
}
