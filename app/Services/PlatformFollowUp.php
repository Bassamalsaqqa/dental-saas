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
            // Apply the limit to actual issues, after resolving legacy managers and unassigned clinics.
            $resolver = new ClinicAdminLifecycleService();
            $accessIssues = [];
            $cursor = 0;
            do {
                $clinics = $this->db->table('clinics')->select('id, name')
                    ->where('status', 'active')->where('id >', $cursor)
                    ->orderBy('id')->limit(100)->get()->getResultArray();
                if (!$clinics) break;
                $admins = $resolver->getClinicAdministrators(array_column($clinics, 'id'));
                foreach ($clinics as $clinic) {
                    $cursor = (int)$clinic['id'];
                    if (($admins[$cursor]['is_healthy'] ?? null) === false) {
                        $accessIssues[] = $clinic + ['issue'=>'Access', 'target'=>'access'];
                        if (count($accessIssues) === 100) break 2;
                    }
                }
            } while (count($clinics) === 100);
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
