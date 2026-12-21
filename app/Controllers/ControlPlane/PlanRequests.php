<?php

namespace App\Controllers\ControlPlane;

use App\Controllers\BaseController;
use App\Libraries\PlatformPage;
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

        $filters = $this->filters();
        $selectedId = ControlPlaneSubscriptionService::positiveId($this->request->getGet('request_id'));
        $query = $this->directory();
        if ($filters['request_status'] !== '') {
            $query->where('plan_requests.status', $filters['request_status']);
        }
        if ($filters['request_q'] !== '') {
            $query->groupStart()
                ->like('clinics.name', $filters['request_q'])
                ->orLike('requested_plan.name', $filters['request_q'])
                ->orLike('current_plan.name', $filters['request_q'])
                ->groupEnd();
        }
        $counts = (new PlanRequestModel())->withoutTenantScope()
            ->select('status, COUNT(*) AS total')->groupBy('status')->findAll();
        $stats = array_column($counts, 'total', 'status');
        $stats['total'] = array_sum($stats);
        $total = $filters['request_status'] !== '' || $filters['request_q'] !== '' ? $query->countAllResults(false) : $stats['total'];
        $paging = new PlatformPage($total, $this->request->getGet('page'));
        $requests = $query->orderBy('plan_requests.created_at', 'DESC')->orderBy('plan_requests.id', 'DESC')
            ->findAll($paging->size, $paging->offset);
        $byId = array_column($requests, null, 'id');
        // A request may have left the filtered queue on approval. Keep the exact record reachable.
        if ($selectedId && !isset($byId[$selectedId])) {
            $selected = $this->directory()->where('plan_requests.id', $selectedId)->first();
            if ($selected) $byId[$selectedId] = $selected;
        }

        return $this->view('control_plane/plan_requests', [
            'title'=>lang('UI.cpRequests'),
            'planRequests'=>$requests, 'requestDetails'=>$byId, 'selectedRequest'=>$selectedId,
            'requestClinics'=>(new ClinicModel())->select('id, name')->orderBy('name')->orderBy('id')->findAll(),
            'requestPlans'=>(new PlanModel())->select('id, name')->where('status', 'active')->orderBy('name')->orderBy('id')->findAll(),
            'requestStats'=>$stats, 'requestFilters'=>$filters, 'paging'=>$paging,
        ]);
    }

    private function directory(): PlanRequestModel
    {
        return (new PlanRequestModel())->withoutTenantScope()
            ->select('plan_requests.id, plan_requests.clinic_id, plan_requests.status, plan_requests.requested_plan_id,
                plan_requests.current_plan_id, plan_requests.requested_duration, plan_requests.created_at, plan_requests.decision_reason,
                clinics.name AS clinic_name, requested_plan.name AS requested_plan_name,
                requested_plan.status AS requested_status, current_plan.name AS current_plan_name')
            ->join('clinics', 'clinics.id = plan_requests.clinic_id', 'left')
            ->join('plans AS requested_plan', 'requested_plan.id = plan_requests.requested_plan_id', 'left')
            ->join('plans AS current_plan', 'current_plan.id = plan_requests.current_plan_id', 'left');
    }

    private function filters(): array
    {
        return [
            'request_status'=>PlatformPage::option($this->request->getGet('request_status'), ['pending','approved','rejected']),
            'request_q'=>PlatformPage::text($this->request->getGet('request_q')),
        ];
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
        ), 'create');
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
        ), 'approve', $id);
    }

    public function reject(int $id)
    {
        return $this->outcome($this->subscriptionService->rejectPlanRequest($id, $this->request->getPost('decision_reason')), 'reject', $id);
    }

    public function delete(int $id)
    {
        return $this->outcome($this->subscriptionService->deletePlanRequest($id), 'delete', $id);
    }

    private function outcome(array $result, string $action, int $id = 0)
    {
        $params = $this->filters();
        $page = ControlPlaneSubscriptionService::positiveId($this->request->getGet('page'));
        if ($page > 1) $params['page'] = $page;
        $success = $result['success'];
        $id = $result['request_id'] ?? $id;
        if ($id && !($action === 'delete' && $success)) $params['request_id'] = $id;
        if (!$success && $result['code'] !== 'commit_uncertain') {
            if ($action === 'create') {
                $this->flashFormInput(['clinic_id','requested_plan_id','requested_duration']);
                session()->setFlashdata('queue_request_error', true);
            } elseif ($action === 'reject') {
                $this->flashFormInput(['decision_reason']);
            }
        }
        return redirect()->to(base_url(PlatformPage::path('plan-requests', $params)))->with(
            $success ? 'success' : 'error',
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
