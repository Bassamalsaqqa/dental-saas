<?php

declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/** Check the current assignment, never the original doctor on an amended booking. */
final class ClinicDutyImpact
{
    public function __construct(private BaseConnection $db) {}

    /** Called after the membership writer has locked the clinic and reviewed the target. */
    public function blocks(int $clinic, int $person, ?array $nextRole = null): bool
    {
        if ($this->db->transDepth < 1) throw new \LogicException('Membership transaction required');
        if ($nextRole && ProviderDirectoryService::isDoctorRole($nextRole['slug'], (int)($nextRole['is_doctor'] ?? 0))) {
            return false;
        }
        if ($nextRole && $this->db->tableExists('clinic_provider_profiles')
            && $this->db->table('clinic_provider_profiles')->where([
                'clinic_id'=>$clinic, 'user_id'=>$person, 'is_clinician'=>1,
            ])->countAllResults()) {
            // A qualifying local profile survives a change of primary duty.
            return false;
        }
        return $this->visits($clinic, $person, 1) !== [];
    }

    /** A shared role edit must not silently retire assigned clinicians across clinics.
     * Move affected people individually so each departure uses the visit check. */
    public function removesRoster(array $before, array $after): bool
    {
        if ($this->db->transDepth < 1) throw new \LogicException('Role transaction required');
        if (empty($before['is_active'])) return false;
        $disabling = empty($after['is_active']);
        $doctor = ProviderDirectoryService::isDoctorRole($before['slug'], (int)($before['is_doctor'] ?? 0));
        if (!$disabling && (!$doctor || ProviderDirectoryService::isDoctorRole($after['slug'], (int)($after['is_doctor'] ?? 0)))) {
            return false;
        }
        $members = $this->db->table('clinic_users m')->select('m.id')
            ->where('m.role_id', (int)$before['id'])->where('m.status', 'active');
        if ($before['clinic_id'] !== null) $members->where('m.clinic_id', (int)$before['clinic_id']);
        if ($this->db->tableExists('clinic_provider_profiles')) {
            $members->join('clinic_provider_profiles p', 'p.clinic_id=m.clinic_id AND p.user_id=m.user_id AND p.is_clinician=1', 'left');
            if (!$doctor) $members->where('p.id IS NOT NULL', null, false);
            elseif (!$disabling) $members->where('p.id', null);
        } elseif (!$doctor) {
            return false;
        }
        return (bool)$this->db->query($members->limit(1)->getCompiledSelect().' LOCK IN SHARE MODE')->getRowArray();
    }

    /** Only visit identifiers and clinic-local schedule fields may reach the staff review. */
    public function visits(int $clinic, int $person, int $limit = 101): array
    {
        if ($clinic < 1 || $person < 1) throw new \InvalidArgumentException('Clinic and staff member required');
        if (!$this->db->fieldExists('provider_user_id', 'appointments')) return [];
        $zone = (new ClinicSchedulingSettings($this->db))->timezone($clinic);
        $now = ClinicTemporalPolicyService::now($zone);
        $schedule = new AppointmentEffectiveSchedule($this->db);
        $query = $schedule->builder()->select('id, appointment_date, appointment_time, duration, status')
            ->where(['clinic_id'=>$clinic, 'provider_user_id'=>$person, 'deleted_at'=>null])
            ->whereNotIn('status', ['completed','cancelled','no_show'])
            ->orderBy('appointment_date')->orderBy('appointment_time')->orderBy('id');
        $visits = [];
        for ($offset = 0; ; $offset += 100) {
            $batch = (clone $query)->get(100, $offset)->getResultArray();
            $encounters = $schedule->encounterIds($clinic, array_column($batch,'id'));
            foreach ($batch as $visit) {
                // Elapsed slot time never resolves an open encounter.
                if (!isset($encounters[$visit['id']]) && in_array($visit['status'], \App\Libraries\AppointmentLabels::BOOKED, true)
                    && ClinicTemporalPolicyService::classifyAppointment((string)$visit['appointment_date'],
                        (string)$visit['appointment_time'], (int)$visit['duration'], $zone, $now)
                        === ClinicTemporalPolicyService::STATE_ELAPSED) continue;
                $visits[] = $visit;
                if (count($visits) >= $limit) return $visits;
            }
            if (count($batch) < 100) return $visits;
        }
    }
}
