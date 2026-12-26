<?php

namespace App\Controllers\ControlPlane;

use App\Controllers\BaseController;
use App\Models\ControlPlaneAuditModel;
use App\Models\ClinicModel;
use App\Libraries\ActivityPresentation;
use App\Libraries\PersonNameSearch;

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
        $limit = min(100, ActivityPresentation::id($limitRaw) ?? 100);
        $offset = (is_numeric($offsetRaw) ? (int) $offsetRaw : 0);

        if ($offset < 0) $offset = 0;

        try {
            $query = $this->activityQuery();
            $total = $query->countAllResults(false);
            $rows = $query->findAll($limit, $offset);

            return $this->response->setHeader('Cache-Control', 'private, no-store')->setJSON([
                'success' => true,
                'activities' => $this->presentRows($rows),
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
            ->select('control_plane_audits.id, control_plane_audits.actor_user_id, control_plane_audits.event_type,
                control_plane_audits.method, control_plane_audits.route, control_plane_audits.ip, control_plane_audits.metadata_json,
                control_plane_audits.created_at, users.first_name, users.last_name')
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
                $normalizedUser = PersonNameSearch::normalize((string) $userId);
                if ($normalizedUser !== '') {
                    $literalUser = PersonNameSearch::literal($builder, $normalizedUser);
                    $builder->groupStart();
                    PersonNameSearch::whereFullName($builder, 'users.first_name', 'users.last_name', $normalizedUser);
                    $builder->orLike('users.email', $literalUser)
                        ->groupEnd();
                }
            }
        }

        return $builder;
    }

    public function export()
    {
        $result = $this->activityQuery()->get();
        $filename = 'control_plane_activity_' . date('Ymd_His') . '.csv';

        $handle = fopen('php://temp', 'w+');
        $readable = $this->request->getGet('format') === 'readable';
        if ($readable) {
            ActivityPresentation::readableCsv($handle);
        } else {
            ActivityPresentation::csv($handle, ['ID','Date','User','Email','Event Type','Method','Route','IP Address','User Agent']);
        }
        do {
            $rows = [];
            while (count($rows) < 100 && ($row = $result->getUnbufferedRow('array'))) {
                $rows[] = $row;
            }
            foreach ($this->presentRows($rows, $readable) as $activity) {
                if ($readable) {
                    ActivityPresentation::readableCsv($handle, $activity);
                } else {
                    ActivityPresentation::csv($handle, [$activity['id'], $activity['created_at'], $activity['user_name'],
                        '', $activity['entity_type'], $activity['action'], '', $activity['ip_address'], '']);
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

    /** Resolve explicit audit references in one bounded lookup. Unknown routes stay private. */
    private function presentRows(array $rows, bool $withNames = true): array
    {
        $ids = [];
        if ($withNames) {
            foreach ($rows as $row) {
                $id = ActivityPresentation::platformClinic($row);
                if ($id) $ids[$id] = $id;
            }
        }
        $clinics = $ids ? array_column((new ClinicModel())->select('id,name')->whereIn('id', array_values($ids))
            ->findAll(), 'name', 'id') : [];
        return array_map(static fn (array $row) => ActivityPresentation::present($row, true, false, $clinics), $rows);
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
}
