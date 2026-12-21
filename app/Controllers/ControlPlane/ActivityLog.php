<?php

namespace App\Controllers\ControlPlane;

use App\Controllers\BaseController;
use App\Models\ControlPlaneAuditModel;
use App\Libraries\ActivityPresentation;

class ActivityLog extends BaseController
{
    protected $auditModel;

    public function __construct()
    {
        $this->auditModel = new ControlPlaneAuditModel();
    }

    public function index()
    {
        return view('control_plane/activity_log', [
            'title' => lang('UI.cpSystemActivity'),
            'pageTitle' => lang('UI.cpSystemActivity'),
            'filters' => ['event_types' => $this->getUniqueEventTypes()],
        ]);
    }

    public function api()
    {
        $limitRaw = $this->request->getGet('limit');
        $offsetRaw = $this->request->getGet('offset');
        $limit = (is_numeric($limitRaw) ? (int) $limitRaw : 50);
        $offset = (is_numeric($offsetRaw) ? (int) $offsetRaw : 0);

        if ($limit <= 0) $limit = 50;
        if ($offset < 0) $offset = 0;

        try {
            $query = $this->activityQuery();
            $total = $query->countAllResults(false);
            $rows = $query->findAll($limit, $offset);

            return $this->response->setJSON([
                'success' => true,
                'activities' => array_map([$this, 'formatActivity'], $rows),
                'total' => $total,
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'PLATFORM_ACTIVITY_FETCH_FAILED');
            return $this->response->setStatusCode(503)->setJSON([
                'success' => false, 'message' => lang('ActivityLog.failedToLoadActivities'),
            ]);
        }
    }

    private function activityQuery(): ControlPlaneAuditModel
    {
        $eventType = $this->request->getGet('event_type');
        $userFilter = $this->request->getGet('user');
        $userId = $userFilter !== null ? $userFilter : $this->request->getGet('user_id');

        $builder = $this->auditModel
            ->select('control_plane_audits.*, users.first_name, users.last_name, users.email')
            ->join('users', 'users.id = control_plane_audits.actor_user_id', 'left')
            ->orderBy('control_plane_audits.created_at', 'DESC')
            ->orderBy('control_plane_audits.id', 'DESC');

        if ($eventType) {
            $builder->where('control_plane_audits.event_type', $eventType);
        }
        if ($userId) {
            if (is_numeric($userId)) {
                $builder->where('control_plane_audits.actor_user_id', $userId);
            } else {
                $builder->groupStart()
                    ->like('users.first_name', $userId)
                    ->orLike('users.last_name', $userId)
                    ->orLike('users.email', $userId)
                    ->groupEnd();
            }
        }

        return $builder;
    }

    public function export()
    {
        $rows = $this->activityQuery()->get()->getResultArray();
        $filename = 'control_plane_activity_' . date('Ymd_His') . '.csv';

        $handle = fopen('php://temp', 'w+');
        fputcsv($handle, [
            'ID',
            'Date',
            'User',
            'Email',
            'Event Type',
            'Method',
            'Route',
            'IP Address',
            'User Agent'
        ], ',', '"', '');

        foreach ($rows as $row) {
            $userName = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
            fputcsv($handle, [
                $row['id'],
                $row['created_at'],
                $userName !== '' ? $userName : 'System',
                $row['email'] ?? '',
                $row['event_type'],
                $row['method'] ?? '',
                $row['route'] ?? '',
                $row['ip'] ?? '',
                $row['user_agent'] ?? ''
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
        return [
            'id' => $activity['id'],
            'user_name' => trim(($activity['first_name'] ?? '') . ' ' . ($activity['last_name'] ?? '')) ?: lang('UI.notificationTypeSystem'),
            'user_email' => $activity['email'] ?? '',
            'action' => $activity['method'] ?? 'INFO',
            'entity_type' => $activity['event_type'], // Mapping event_type to entity_type slot
            'entity_id' => null, // No specific entity ID in this table usually
            'description' => $activity['route'], // Route as description
            'title' => ActivityPresentation::platform((string) $activity['event_type']),
            'icon' => $this->getIconForEvent($activity['event_type']),
            'color' => $this->getColorForEvent($activity['event_type']),
            'ip_address' => $activity['ip'],
            'user_agent' => $activity['user_agent'],
            'metadata' => $activity['metadata_json'] ? json_decode($activity['metadata_json'], true) : null,
            'created_at' => $activity['created_at'],
            'formatted_time' => ActivityPresentation::relativeTime($activity['created_at'])
        ];
    }

    private function getUniqueEventTypes()
    {
        try {
            $query = $this->auditModel->query("SELECT DISTINCT event_type FROM control_plane_audits ORDER BY event_type ASC");
            $result = $query->getResultArray();
            return array_column($result, 'event_type');
        } catch (\Throwable $e) {
            log_message('error', 'PLATFORM_ACTIVITY_FILTERS_FAILED');
            return null;
        }
    }

    private function getIconForEvent($eventType)
    {
        if (strpos($eventType, 'login') !== false) return 'fas fa-sign-in-alt';
        if (strpos($eventType, 'logout') !== false) return 'fas fa-sign-out-alt';
        if (strpos($eventType, 'create') !== false) return 'fas fa-plus-circle';
        if (strpos($eventType, 'update') !== false) return 'fas fa-edit';
        if (strpos($eventType, 'delete') !== false) return 'fas fa-trash';
        if (strpos($eventType, 'view') !== false || strpos($eventType, 'get') !== false) return 'fas fa-eye';
        return 'fas fa-history';
    }

    private function getColorForEvent($eventType)
    {
        if (strpos($eventType, 'delete') !== false) return 'red';
        if (strpos($eventType, 'create') !== false) return 'green';
        if (strpos($eventType, 'update') !== false) return 'blue';
        if (strpos($eventType, 'login') !== false) return 'teal';
        return 'gray';
    }
}
