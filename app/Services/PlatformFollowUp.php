<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ClinicSubscriptionModel;
use CodeIgniter\Database\BaseConnection;

/** Global dashboard only. Keep unknown checks separate from successful empty results. */
final class PlatformFollowUp
{
    public function __construct(private BaseConnection $db) {}

    public function overview(\DateTimeImmutable $nowUtc, string $thirtyDaysThreshold): array
    {
        $followUp = null;
        try {
            $query = $this->db->table('clinics');
            ClinicSubscriptionModel::joinDirectoryWinner($query);
            $candidates = $query->select('clinics.name, winner.*')
                ->where('clinics.status', 'active')
                ->whereIn('winner.status', ['active', 'expired'])
                ->where('winner.end_at <=', $thirtyDaysThreshold)
                ->orderBy('winner.end_at')->orderBy('clinics.id')->limit(100)->get()->getResultArray();
            $followUp = [];
            foreach ($candidates as $term) {
                $standing = ClinicSubscriptionModel::evaluateStanding($term, $nowUtc->getTimestamp());
                if (!in_array($standing['reason'], ['EXPIRED', 'GRACE', 'ACTIVE'], true)
                    || empty($term['end_at']) || $term['end_at'] > $thirtyDaysThreshold) continue;
                $followUp[] = ['id'=>$term['clinic_id'], 'name'=>$term['name'], 'date'=>$term['end_at'],
                    'issue'=>$standing['reason'], 'target'=>'subscription'];
            }
        } catch (\Throwable $e) {
            $followUp = null;
            log_message('warning', 'PLATFORM_FOLLOW_UP_UNAVAILABLE');
        }
        $accessIssues = null;
        try {
            // Narrow the candidates before running the same designation checks as clinic detail.
            $candidates = $this->db->table('settings s')
                ->select('c.id, c.name')->distinct()
                ->join('clinics c', 'c.id = s.clinic_id')
                ->join('users u', 'CAST(u.id AS CHAR) = s.setting_value', 'left', false)
                ->join('clinic_users m', 'm.clinic_id = c.id AND m.user_id = u.id', 'left')
                ->join('roles r', 'r.id = m.role_id', 'left')
                ->where('s.setting_key', ClinicAdminLifecycleService::SETTING_KEY_DESIGNATED_ADMIN)
                ->where('c.status', 'active')
                ->groupStart()->where('u.id', null)->orWhere('u.active !=', 1)
                    ->orWhere('m.id', null)->orWhere('m.status !=', 'active')
                    ->orWhere('r.id', null)->orWhere('r.is_active !=', 1)
                    ->orWhereNotIn('CAST(r.slug AS BINARY)', ClinicAdminLifecycleService::ADMIN_SLUGS)
                    ->orWhere('r.clinic_id <> c.id', null, false)->groupEnd()
                ->orderBy('c.id')->limit(100)->get()->getResultArray();
            $admins = (new ClinicAdminLifecycleService())->getClinicAdministrators(array_column($candidates, 'id'));
            $accessIssues = [];
            foreach ($candidates as $candidate) {
                if (($admins[$candidate['id']]['is_healthy'] ?? null) === false) {
                    $accessIssues[] = $candidate + ['issue'=>'Access', 'target'=>'access'];
                }
            }
        } catch (\Throwable $e) {
            $accessIssues = null;
            log_message('warning', 'PLATFORM_ACCESS_STATUS_UNAVAILABLE');
        }
        $deliveryIssues = null;
        try {
            // NotificationModel stores created_at in the application's local time.
            $storageZone = new \DateTimeZone(date_default_timezone_get());
            $deliveryIssues = $this->db->table('notifications n')
                ->select('c.id, c.name, MIN(n.created_at) AS date, COUNT(*) AS total')
                ->join('clinics c', 'c.id = n.clinic_id')
                ->where('c.status', 'active')->where('n.status', 'failed')
                ->where('n.created_at >=', $nowUtc->modify('-7 days')->setTimezone($storageZone)->format('Y-m-d H:i:s'))
                ->groupBy(['c.id', 'c.name'])->orderBy('date', 'ASC')->orderBy('c.id')
                ->limit(100)->get()->getResultArray();
            foreach ($deliveryIssues as $key=>$issue) {
                $deliveryIssues[$key]['date'] = (new \DateTimeImmutable($issue['date'], $storageZone))
                    ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
        } catch (\Throwable $e) {
            log_message('warning', 'PLATFORM_DELIVERY_STATUS_UNAVAILABLE');
        }

        $checkedAt = $nowUtc->format('Y-m-d H:i:s');
        return compact('followUp', 'accessIssues', 'deliveryIssues', 'checkedAt');
    }
}
