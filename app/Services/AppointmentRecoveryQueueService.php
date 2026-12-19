<?php
namespace App\Services;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
/** Read-only operational attention list, not a recall or contact-attempt ledger. */
final class AppointmentRecoveryQueueService
{
    public function __construct(private ?BaseConnection $db = null) { $this->db ??= Database::connect(); }
    public const STATUSES = ['cancelled', 'no_show'];

    public function window(int $clinicId, ?\DateTimeImmutable $now = null): array
    {
        $tz = (new ClinicSchedulingSettings($this->db))->timezone($clinicId);
        $today = ($now ?? ClinicTemporalPolicyService::now($tz))->setTimezone($tz)->setTime(0, 0);
        return [$today->modify('-29 days')->format('Y-m-d'), $today->format('Y-m-d')];
    }

    public function count(int $clinicId, ?\DateTimeImmutable $now = null): int
    {
        if ($clinicId <= 0) { return 0; }
        [$from, $through] = $this->window($clinicId, $now);
        return $this->baseQuery($clinicId, $from, $through)->countAllResults();
    }

    public function summary(int $clinicId, int $limit = 4, ?\DateTimeImmutable $now = null): array
    {
        if ($clinicId <= 0) { return ['count'=>0,'items'=>[]]; }
        [$from, $through] = $this->window($clinicId, $now);
        $base = $this->baseQuery($clinicId, $from, $through);
        $count=(clone $base)->countAllResults();
        $items=$base->select('a.id,a.patient_id,a.appointment_date,a.appointment_time,a.status,p.first_name,p.last_name')
            ->orderBy('a.appointment_date','DESC')->orderBy('a.appointment_time','DESC')->orderBy('a.id','DESC')->limit(min(100, max(1,$limit)))->get()->getResultArray();
        return ['count'=>$count,'items'=>$items,'from'=>$from,'through'=>$through];
    }

    private function baseQuery(int $clinicId, string $from, string $through): BaseBuilder
    {
        $base = (new AppointmentEffectiveSchedule($this->db))->builder('a')
            ->join('patients p', 'p.id=a.patient_id AND p.clinic_id=a.clinic_id', 'inner')
            ->where('a.clinic_id', $clinicId)->whereIn('a.status', self::STATUSES)
            ->where('a.appointment_date >=', $from)->where('a.appointment_date <=', $through);
        // Legacy schemas differ; apply soft-delete predicates only where supported.
        if ($this->db->fieldExists('deleted_at', 'appointments')) { $base->where('a.deleted_at', null); }
        if ($this->db->fieldExists('deleted_at', 'patients')) { $base->where('p.deleted_at', null); }
        return $base;
    }
}
