<?php

namespace App\Controllers\ControlPlane;

use App\Controllers\BaseController;
use App\Libraries\PlatformFormResult;
use App\Libraries\PlatformPage;
use App\Models\ClinicSubscriptionModel;
use App\Models\PlanModel;
use App\Services\ControlPlaneAuditService;
use App\Services\PlatformPlanEditor;
use CodeIgniter\Exceptions\PageNotFoundException;

class Plans extends BaseController
{
    private const CREATE_MODAL = 'studio_platform_plan_create';

    private ControlPlaneAuditService $auditService;

    public function __construct()
    {
        $this->auditService = new ControlPlaneAuditService();
    }

    private function filters(): array
    {
        return [
            'q'=>PlatformPage::text($this->request->getGet('q')),
            'status'=>PlatformPage::option($this->request->getGet('status'), ['active', 'inactive']),
            'duration'=>PlatformPage::option($this->request->getGet('duration'), PlatformPlanEditor::TERMS),
            'page'=>PlatformPage::text($this->request->getGet('page')),
        ];
    }

    private function retryPath(string $path, array $feedback): string
    {
        $token = PlatformFormResult::issue(session(), $path, $feedback);
        return $path . (str_contains($path, '?') ? '&' : '?') . 'retry=' . $token;
    }

    private function result(string $path, array $feedback, string $anchor = '')
    {
        return redirect()->to(base_url($this->retryPath($path, $feedback)) . $anchor);
    }

    private function feedback(string $path, ?array $plan = null): array
    {
        $feedback = PlatformFormResult::take(session(), $path, $this->request->getGet('retry'),
            review: static function (array $data) use ($plan): array {
                // Never pair an old draft with today's revision, even after switching languages.
                if ($plan && isset($data['draft']) && ($data['draft']['plan_revision'] ?? null) !== PlatformPlanEditor::revision($plan)) {
                    unset($data['draft']);
                    $data['problem'] = 'planChanged';
                }
                return $data;
            }) ?? [];
        // Validate the recovered controls in the current language without saving anything.
        $feedback['errors'] = isset($feedback['draft'])
            ? PlatformPlanEditor::submission($feedback['draft'], $plan)['errors'] : [];
        $feedback['error'] = isset($feedback['problem']) ? lang('Studio.' . $feedback['problem']) : null;
        $feedback['platformOutcome'] = [
            'success'=>isset($feedback['success']) ? lang('Studio.' . $feedback['success']) : null,
        ];
        return $feedback;
    }

    public function index()
    {
        $this->auditService->logEvent('surface_get', ['route'=>'/controlplane/plans']);
        $filters = $this->filters();
        $feedback = $this->feedback(PlatformPage::path('plans', $filters));
        $query = new PlanModel();
        if ($filters['status'] !== '') $query->where('status', $filters['status']);
        if ($filters['q'] !== '') $query->like('name', $filters['q']);
        if ($filters['duration'] !== '') {
            $query->where("LOWER(JSON_UNQUOTE(JSON_EXTRACT(limits_json, '$.duration'))) = "
                . db_connect()->escape($filters['duration']), null, false);
        }
        $paging = new PlatformPage($query->countAllResults(false), $filters['page']);
        $filters['page'] = $paging->number > 1 ? (string) $paging->number : '';
        $plans = $query->orderBy('id', 'DESC')->findAll($paging->size, $paging->offset);
        $usage = [];
        if ($plans) {
            $counts = (new ClinicSubscriptionModel())->withoutTenantScope()
                ->select('plan_id, COUNT(*) as total')->whereIn('plan_id', array_column($plans, 'id'))
                ->groupBy('plan_id')->findAll();
            $usage = array_column($counts, 'total', 'plan_id');
        }

        return $this->directory($filters, $paging, $plans, $usage, $feedback);
    }

    private function directory(array $filters, PlatformPage $paging, array $plans, array $usage, array $feedback): string
    {
        // The shared native dialog reads old input and errors. Mask unrelated redirects even on a fresh list.
        $data = compact('filters', 'paging', 'plans', 'usage') + [
            'title'=>lang('UI.cpPlans'), 'saved'=>$feedback['saved'] ?? null,
            'error'=>$feedback['error'], 'planErrors'=>$feedback['errors'],
            'planEditor'=>PlatformPlanEditor::form(null, $feedback['draft'] ?? []),
            'languageRetry'=>$feedback['languageRetry'] ?? null, 'platformOutcome'=>$feedback['platformOutcome'],
            'fullPagePath'=>$feedback['fullPagePath'] ?? null,
        ];
        return PlatformFormResult::render(session(), $feedback, fn() => view('control_plane/plans', $data));
    }

    public function create()
    {
        return $this->editor(null);
    }

    public function edit(int $id)
    {
        return $this->editor($this->getPlan($id));
    }

    private function getPlan(int $id): array
    {
        $plan = (new PlanModel())->find($id);
        if (!$plan) throw PageNotFoundException::forPageNotFound(lang('Studio.planMissing'));
        return $plan;
    }

    private function editor(?array $plan)
    {
        $endpoint = $plan ? 'plans/' . (int) $plan['id'] : 'plans';
        $this->auditService->logEvent('surface_get', ['route'=>'/controlplane/' . $endpoint . ($plan ? '/edit' : '/create')]);
        $filters = $this->filters();
        $feedback = $this->feedback(PlatformPage::path($endpoint . ($plan ? '/edit' : '/create'), $filters), $plan);
        try {
            $planEditor = PlatformPlanEditor::form($plan, $feedback['draft'] ?? []);
        } catch (\UnexpectedValueException $error) {
            $planEditor = null;
        }
        return view('control_plane/plan_form', compact('plan', 'planEditor') + [
            'title'=>lang($plan ? 'Studio.planEdit' : 'Studio.planCreate'),
            'listPath'=>PlatformPage::path('plans', $filters) . '#plan-' . ($plan['id'] ?? 'create'),
            'actionPath'=>PlatformPage::path($endpoint, $filters),
            'error'=>$feedback['error'], 'errors'=>$feedback['errors'], 'recovered'=>isset($feedback['draft']),
            'languageRetry'=>$feedback['languageRetry'] ?? null, 'platformOutcome'=>$feedback['platformOutcome'],
        ]);
    }

    public function store()
    {
        return $this->save(null);
    }

    public function update(int $id)
    {
        return $this->save($this->getPlan($id));
    }

    private function draft(array $post): array
    {
        $draft = PlatformFormResult::fields($this->request, [
            'name','price','duration','status','description', ...array_keys(PlatformPlanEditor::LIMITS),
        ]);
        // Retain only the named checkbox controls, including explicit unchecked values.
        foreach (PlatformPlanEditor::FEATURES as [$path]) {
            $keys = explode('.', $path);
            $value = $post['features'] ?? [];
            foreach ($keys as $key) $value = is_array($value) ? ($value[$key] ?? null) : null;
            if (!in_array($value, ['0', '1'], true)) continue;
            foreach (array_reverse($keys) as $key) $value = [$key=>$value];
            $draft['features'] = array_replace_recursive($draft['features'] ?? [], $value);
        }
        return $draft;
    }

    private function save(?array $plan)
    {
        $model = new PlanModel();
        $post = $this->request->getPost();
        $filters = $this->filters();
        $list = PlatformPage::path('plans', $filters);
        $modal = !$plan && ($post['source_modal'] ?? '') === self::CREATE_MODAL;
        $endpoint = $plan ? 'plans/' . (int) $plan['id'] : 'plans';
        $retry = $modal ? $list : PlatformPage::path($endpoint . ($plan ? '/edit' : '/create'), $filters);
        $revision = $post['plan_revision'] ?? null;
        if ($plan && $revision !== PlatformPlanEditor::revision($plan)) {
            return $this->result($retry, ['problem'=>'planChanged']);
        }
        try {
            $result = PlatformPlanEditor::submission($post, $plan);
        } catch (\UnexpectedValueException|\JsonException $error) {
            return $this->result($retry, ['problem'=>'planUnreadable']);
        }
        if ($result['errors']) {
            $draft = $this->draft($post);
            if ($plan) $draft['plan_revision'] = $revision;
            if (!$modal) return $this->result($retry, compact('draft'));
            // Only the dialog's explicit full-page link carries this attempt into the standalone form.
            $fullPagePath = $this->retryPath(PlatformPage::path('plans/create', $filters), compact('draft'));
            $draft['source_modal'] = self::CREATE_MODAL;
            return $this->result($retry, compact('draft', 'fullPagePath'), '#plan-create');
        }
        $payload = $result['changes'];
        if ($plan) {
            $id = (int) $plan['id'];
            $error = $model->changeIfCurrent($id, $revision, $payload);
            if ($error !== '') return $this->result($retry, ['problem'=>$error]);
        } else {
            $id = $model->insert($payload);
            if (!$id) return $this->result($list, ['problem'=>'planSaveUnknown']);
        }
        $this->auditService->logEvent($plan ? 'plan_update' : 'plan_create', [
            'route'=>'/controlplane/' . $endpoint, 'method'=>'POST',
            'metadata'=>['plan_id'=>$id, 'name'=>$payload['name']],
        ]);
        return $this->result($list, [
            'success'=>$plan ? 'planUpdated' : 'planCreated', 'saved'=>['id'=>$id, 'name'=>$payload['name']],
        ], '#plan-' . $id);
    }

    public function toggle(int $id)
    {
        return $this->rowAction($id, false);
    }

    public function delete(int $id)
    {
        return $this->rowAction($id, true);
    }

    private function rowAction(int $id, bool $delete)
    {
        $model = new PlanModel();
        $plan = $model->find($id);
        $next = ($plan['status'] ?? '') === 'active' ? 'inactive' : 'active';
        $error = $plan ? $model->changeIfCurrent($id, $this->request->getPost('plan_revision'),
            $delete ? null : ['status'=>$next]) : 'planMissing';
        $message = $error ?: ($delete ? 'planDeleted' : 'planNewStatus');
        $result = ['success'=>$error === '', 'message'=>lang('Studio.' . $message)];
        if ($result['success']) {
            $action = $delete ? 'delete' : 'toggle';
            if (!$delete) $result['new_status'] = $next;
            $this->auditService->logEvent('plan_' . $action, [
                'route'=>"/controlplane/plans/$id/$action", 'method'=>'POST',
                'metadata'=>['plan_id'=>$id] + ($delete ? ['name'=>$plan['name']] : ['status'=>$next]),
            ]);
        }
        if ($this->request->isAJAX()) {
            return $this->response->setStatusCode($error === '' ? 200 : 409)->setJSON($result);
        }
        return $this->result(PlatformPage::path('plans', $this->filters()),
            [$error === '' ? 'success' : 'problem'=>$message], !$delete && !$error ? '#plan-' . $id : '');
    }
}
