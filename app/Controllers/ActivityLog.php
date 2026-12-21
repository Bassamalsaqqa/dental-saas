<?php

namespace App\Controllers;

use App\Libraries\ActivityPresentation;
use App\Models\ActivityLogModel;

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
        ]);
    }

    public function api()
    {
        // Check if user is logged in
        if (!session()->get('user_id')) {
            return $this->response->setJSON([
                'success' => false,
                'message' => 'Not authenticated'
            ]);
        }

        // Check permission
        if (!has_permission('activity_log', 'view')) {
            return $this->response->setJSON([
                'success' => false,
                'message' => 'Permission denied'
            ]);
        }

        // S4-02b: Fail closed if clinic context is missing
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $limitRaw = $this->request->getGet('limit');
        $offsetRaw = $this->request->getGet('offset');
        $limit = (is_numeric($limitRaw) ? (int) $limitRaw : 50);
        $offset = (is_numeric($offsetRaw) ? (int) $offsetRaw : 0);
        if ($limit <= 0) {
            $limit = 50;
        }
        if ($offset < 0) {
            $offset = 0;
        }
        try {
            [$builder, $filtered] = $this->activityQuery($clinicId);
            $total = (clone $builder)->countAllResults();
            $rows = $builder->limit($limit, $offset)->get()->getResultArray();
            $all = $filtered ? $this->activityLogModel->builder()
                ->where('activity_logs.clinic_id', $clinicId)->countAllResults() : $total;

            return $this->response->setJSON([
                'success' => true,
                'activities' => array_map([$this, 'formatActivity'], $rows),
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
        $builder->select('activity_logs.*, users.first_name, users.last_name, users.email');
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
            $builder->groupStart()
                ->like('users.first_name', $userQuery)
                ->orLike('users.last_name', $userQuery)
                ->orLike('users.email', $userQuery)
                ->groupEnd();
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

        [$builder] = $this->activityQuery($clinicId);
        $rows = $builder->get()->getResultArray();
        $filename = 'activity_log_' . date('Ymd_His') . '.csv';

        $handle = fopen('php://temp', 'w+');
        fputcsv($handle, [
            'ID',
            'Date',
            'User',
            'Email',
            'Action',
            'Entity Type',
            'Entity ID',
            'Description',
            'IP Address',
            'User Agent'
        ], ',', '"', '');

        foreach ($rows as $row) {
            $userName = $this->activityActorName($row);
            fputcsv($handle, [
                $row['id'],
                $row['created_at'],
                $userName !== '' ? $userName : 'System',
                $row['email'] ?? '',
                $row['action'],
                $row['entity_type'],
                $row['entity_id'],
                $row['description'],
                $row['ip_address'],
                $row['user_agent']
            ], ',', '"', '');
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $this->response
            ->setHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->setBody($csv);
    }

    private function formatActivity($activity)
    {
        $actionConfig = ActivityPresentation::describe((string) $activity['entity_type'], (string) $activity['action']);

        return [
            'id' => $activity['id'],
            'user_name' => $this->activityActorName($activity),
            'user_email' => $activity['email'],
            'action' => $activity['action'],
            'entity_type' => $activity['entity_type'],
            'entity_id' => $activity['entity_id'],
            'description' => $activity['description'] ?? $actionConfig['title'],
            'title' => $actionConfig['title'],
            'icon' => $actionConfig['icon'],
            'color' => $actionConfig['color'],
            'ip_address' => $activity['ip_address'],
            'user_agent' => $activity['user_agent'],
            'metadata' => $activity['metadata'] ? json_decode($activity['metadata'], true) : null,
            'created_at' => $activity['created_at'],
            'formatted_time' => ActivityPresentation::relativeTime($activity['created_at'])
        ];
    }

    private function activityActorName(array $activity): string
    {
        $meta = json_decode((string) ($activity['metadata'] ?? ''), true);
        if (array_key_exists('user_id', $activity) && $activity['user_id'] === null
            && ($activity['action'] ?? '') === 'contract_sign'
            && ($activity['entity_type'] ?? '') === 'patient'
            && is_array($meta) && ($meta['actor_type'] ?? '') === 'kiosk'
            && array_key_exists('staff_user_id', $meta) && $meta['staff_user_id'] === null) {
            return lang('ActivityLog.patientKiosk');
        }
        return trim(($activity['first_name'] ?? '') . ' ' . ($activity['last_name'] ?? ''));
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
        if (!$clinicId) {
            return [];
        }

        return $this->activityLogModel->getEntityActivities($entityType, $entityId, $limit, $clinicId);
    }

    public function getUserActivities($userId, $limit = 50)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return [];
        }

        return $this->activityLogModel->getUserActivities($userId, $limit, $clinicId);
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
