<?php

namespace App\Controllers;

use App\Libraries\ActivityPresentation;
use App\Libraries\PersonNameSearch;
use App\Models\ActivityLogModel;
use App\Services\PlanGuard;

class ActivityLog extends BaseController
{
    protected $activityLogModel;

    public function __construct()
    {
        $this->activityLogModel = new ActivityLogModel();
    }

    public function index()
    {
        // Check if user is logged in
        if (!session()->get('user_id')) {
            return redirect()->to('/auth/login');
        }

        // Check permission
        if (!has_permission('activity_log', 'view')) {
            return redirect()->to('/dashboard')->with('error', lang('ActivityLog.denied'));
        }

        // S4-02b: Fail closed if clinic context is missing
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', lang('ActivityLog.chooseClinic'));
        }

        return $this->view('activity_log/index', [
            'title' => lang('ActivityLog.title'),
            'pageTitle' => lang('ActivityLog.title'),
            'filters' => $this->getFilters($clinicId),
            'canExport' => (new PlanGuard())->reportGrants((int)$clinicId)['export'],
        ]);
    }

    public function api()
    {
        // Check if user is logged in
        if (!session()->get('user_id')) {
            return $this->response->setJSON([
                'success' => false,
                'message' => lang('ActivityLog.denied')
            ]);
        }

        // Check permission
        if (!has_permission('activity_log', 'view')) {
            return $this->response->setJSON([
                'success' => false,
                'message' => lang('ActivityLog.denied')
            ]);
        }

        // S4-02b: Fail closed if clinic context is missing
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $limitRaw = $this->request->getGet('limit');
        $offsetRaw = $this->request->getGet('offset');
        $limit = min(100, ActivityPresentation::id($limitRaw) ?? 100);
        $offset = (is_numeric($offsetRaw) ? (int) $offsetRaw : 0);
        if ($offset < 0) {
            $offset = 0;
        }
        try {
            [$builder, $filtered] = $this->activityQuery($clinicId);
            $total = (clone $builder)->countAllResults();
            $rows = $builder->limit($limit, $offset)->get()->getResultArray();
            $all = $filtered ? $this->activityLogModel->builder()
                ->where('activity_logs.clinic_id', $clinicId)->countAllResults() : $total;

            $permissions = [];
            $availableCache = [];
            $activities = $this->presentBatch((int) $clinicId, $rows, $permissions, $availableCache, true, $this->clinicZone());

            return $this->response->setHeader('Cache-Control', 'private, no-store')->setJSON([
                'success' => true,
                'activities' => $activities,
                'total_all' => $all,
                'total_filtered' => $total,
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'ACTIVITY_FETCH_FAILED');
            return $this->response->setStatusCode(503)->setJSON([
                'success' => false, 'message' => lang('ActivityLog.failedToLoadActivities'),
            ]);
        }
    }

    /** Keep the clinic, search and stable ordering identical for the screen and CSV. */
    private function activityQuery(int $clinicId): array
    {
        $entityType = $this->request->getGet('entity_type');
        $action = $this->request->getGet('action');
        $userFilter = $this->request->getGet('user');
        if ($userFilter === null) {
            $userFilter = $this->request->getGet('user_id');
        }

        [$userId, $userQuery] = $this->parseUserFilter($userFilter);

        $builder = $this->activityLogModel->builder();
        $builder->select('activity_logs.id, activity_logs.user_id, activity_logs.action, activity_logs.entity_type,
            activity_logs.entity_id, activity_logs.ip_address, activity_logs.metadata, activity_logs.created_at,
            activity_logs.description,
            users.first_name, users.last_name');
        $builder->join('users', 'users.id = activity_logs.user_id', 'left');
        $builder->where('activity_logs.clinic_id', $clinicId);

        if ($entityType) {
            $builder->where('activity_logs.entity_type', $entityType);
        }
        if ($action) {
            $builder->where('activity_logs.action', $action);
        }
        if ($userId) {
            $builder->where('activity_logs.user_id', $userId);
        } elseif ($userQuery) {
            $normalizedUser = PersonNameSearch::normalize($userQuery);
            if ($normalizedUser !== '') {
                $literalUser = PersonNameSearch::literal($builder, $normalizedUser);
                $builder->groupStart();
                PersonNameSearch::whereFullName($builder, 'users.first_name', 'users.last_name', $normalizedUser);
                $builder->orLike('users.email', $literalUser)
                    ->groupEnd();
            }
        }

        $builder->orderBy('activity_logs.created_at', 'DESC')->orderBy('activity_logs.id', 'DESC');
        return [$builder, $entityType || $action || $userId || $userQuery];
    }

    public function export()
    {
        if (!session()->get('user_id')) {
            return redirect()->to('/auth/login');
        }

        if (!has_permission('activity_log', 'view')) {
            return redirect()->to('/dashboard')->with('error', lang('ActivityLog.denied'));
        }

        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', lang('ActivityLog.chooseClinic'));
        }

        if (!(new PlanGuard())->canExportReport((int)$clinicId, false)) {
            return redirect()->to('/activity-log')->with('error', lang('ActivityLog.denied'));
        }

        $readable = $this->request->getGet('format') === 'readable';
        $zone = $readable ? $this->clinicZone() : null;
        [$builder] = $this->activityQuery($clinicId);
        $result = $builder->get();
        $filename = 'activity_log_' . date('Ymd_His') . '.csv';

        $handle = fopen('php://temp', 'w+');
        if ($readable) {
            ActivityPresentation::readableCsv($handle);
        } else {
            ActivityPresentation::csv($handle, ['ID','Date','User','Email','Action','Entity Type','Entity ID',
                'Description','IP Address','User Agent']);
        }
        $permissions = [];
        $availableCache = [];
        do {
            $rows = [];
            while (count($rows) < 100 && ($row = $result->getUnbufferedRow('array'))) {
                $rows[] = $row;
            }
            if ($rows === []) {
                break;
            }
            foreach ($this->presentBatch((int) $clinicId, $rows, $permissions, $availableCache, $readable, $zone) as $activity) {
                if ($readable) {
                    ActivityPresentation::readableCsv($handle, $activity);
                } else {
                    ActivityPresentation::csv($handle, [$activity['id'], $activity['created_at'], $activity['user_name'],
                        '', $activity['action'], $activity['entity_type'], $activity['entity_id'], $activity['title'],
                        $activity['ip_address'], '']);
                }
            }
        } while (count($rows) === 100);

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $this->response
            ->setHeader('Cache-Control', 'private, no-store')
            ->setHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->setBody($csv);
    }

    /** Standard CSV only prints title deltas; readable CSV and API inspect all permitted details and links. */
    private function needsInspection(array $row, bool $includeDetails): bool
    {
        if ($includeDetails) {
            return true;
        }
        $type = $row['entity_type'] ?? '';
        return in_array($type, ['finance', 'finance_transfer'], true)
            || (in_array($type, ['treatment', 'examination', 'prescription'], true) && ($row['action'] ?? '') === 'update');
    }

    /** Resolve clinic-scoped references and legacy payment amounts in one bounded batch. */
    private function presentBatch(
        int $clinicId,
        array $rows,
        array &$permissions,
        array &$availableCache,
        bool $includeDetails,
        ?\DateTimeZone $zone
    ): array {
        if ($rows === []) {
            return [];
        }
        $can = static function (string $module, string $action) use (&$permissions): bool {
            $key = $module . ':' . $action;
            // Older audit events can combine document, payroll and provider values.
            return $permissions[$key] ??= has_permission($module, $action)
                && ($module !== 'finance' || (new \App\Services\PermissionService())->maySeeTeamEarnings((int)session()->get('user_id')));
        };
        $inspectRows = $includeDetails ? $rows : array_values(array_filter(
            $rows,
            fn (array $row): bool => $this->needsInspection($row, false)
        ));
        $types = array_values(array_unique(array_column($inspectRows, 'entity_type')));
        $links = $types === [] ? [] : ActivityPresentation::links($can, $types);
        $lookupLinks = $links;
        if (in_array('finance_transfer', $types, true) && $can('finance', 'view')) {
            $lookupLinks['finance_transfer'] = base_url('finance/transfers');
        }
        $inspectPeriods = in_array('finance_period', $types, true) && $can('finance', 'view') && $can('finance', 'edit')
            && (new \App\Services\PlanGuard())->financePageGrants($clinicId)['finance'];
        $inspectCounts = in_array('cash_drawer', $types, true) && $can('finance', 'view') && $can('finance', 'reports')
            && (new \App\Services\PlanGuard())->financePageGrants($clinicId)['finance'];
        $unresolvedRows = [];
        $unresolvedLinks = [];
        foreach ($inspectRows as $row) {
            $type = $row['entity_type'] ?? '';
            $idKey = ActivityPresentation::id($row['entity_id'] ?? null);
            if ($idKey === null || !isset($lookupLinks[$type]) || array_key_exists($idKey, $availableCache[$type] ?? [])) {
                continue;
            }
            $unresolvedRows[] = $row;
            $unresolvedLinks[$type] = $lookupLinks[$type];
        }
        $batchAvailable = [];
        if ($unresolvedRows !== []) {
            $fetched = $this->activityLogModel->availableRecords($clinicId, $unresolvedRows, $unresolvedLinks);
            foreach ($unresolvedRows as $row) {
                $type = $row['entity_type'] ?? '';
                $idKey = ActivityPresentation::id($row['entity_id'] ?? null);
                if ($idKey === null || !isset($unresolvedLinks[$type])) {
                    continue;
                }
                $found = isset($fetched[$type][$idKey]);
                $batchAvailable[$type][$idKey] = $found;
                if (count($availableCache[$type] ?? []) < 2000 || array_key_exists($idKey, $availableCache[$type] ?? [])) {
                    $availableCache[$type][$idKey] = $found;
                }
            }
        }
        if (isset($links['finance'])) {
            $rows = $this->activityLogModel->withPaymentAmounts($clinicId, $rows);
        }
        $activities = [];
        foreach ($rows as $row) {
            $type = $row['entity_type'] ?? '';
            $idKey = ActivityPresentation::id($row['entity_id'] ?? null);
            $inspect = $idKey !== null && isset($lookupLinks[$type])
                && ($availableCache[$type][$idKey] ?? $batchAvailable[$type][$idKey] ?? false);
            if ($includeDetails && $inspect && $type === 'appointment' && ($row['action'] ?? '') === 'status' && !$can('finance', 'view')) {
                $row['metadata'] = null;
            }
            if ($type === 'user' && ($row['action'] ?? '') === 'commission_basis' && !$can('finance','view')) {
                $row['metadata'] = null;
            }
            // A count is the clinic-scoped audit event itself. Its day is not a finance document ID.
            $activity = $this->formatActivity($row, $inspect || ($type === 'cash_drawer' && $inspectCounts)
                || ($type === 'finance_period' && $inspectPeriods), $zone);
            if ($includeDetails) {
                if ($type === 'finance_transfer' && $inspect) {
                    $activity['entity_url'] = base_url('finance/transfers');
                } elseif ($inspect && isset($links[$type]) && ($row['action'] ?? '') !== 'delete'
                    && !($type === 'inventory' && ($row['action'] ?? '') === 'usage')) {
                    $activity['entity_url'] = rtrim($links[$type], '/') . '/' . $idKey;
                }
            }
            $activities[] = $activity;
        }
        return $activities;
    }

    private function clinicZone(): ?\DateTimeZone
    {
        $name = settings()->get('timezone');
        return is_string($name) && in_array($name, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)
            ? new \DateTimeZone($name) : null;
    }

    private function formatActivity(array $activity, bool $canInspect = false, ?\DateTimeZone $zone = null): array
    {
        return ActivityPresentation::present($activity, false, $canInspect, clinicZone: $zone);
    }

    private function getFilters(int $clinicId): ?array
    {
        try {
            return $this->activityLogModel->getFiltersByClinic($clinicId);
        } catch (\Throwable $e) {
            log_message('error', 'ACTIVITY_FILTERS_FAILED');
            return null;
        }
    }

    public function getEntityActivities($entityType, $entityId, $limit = 20)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId || !session()->get('user_id') || !has_permission('activity_log', 'view')) {
            return [];
        }

        return array_map([$this, 'formatActivity'],
            $this->activityLogModel->getEntityActivities($entityType, $entityId, $limit, $clinicId));
    }

    public function getUserActivities($userId, $limit = 50)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId || !session()->get('user_id') || !has_permission('activity_log', 'view')) {
            return [];
        }

        return array_map([$this, 'formatActivity'],
            $this->activityLogModel->getUserActivities($userId, $limit, $clinicId));
    }

    private function parseUserFilter($userFilter): array
    {
        $userFilter = is_string($userFilter) ? trim($userFilter) : '';
        if ($userFilter === '') {
            return [null, null];
        }

        if (ctype_digit($userFilter)) {
            return [(int) $userFilter, null];
        }

        return [null, $userFilter];
    }
}
