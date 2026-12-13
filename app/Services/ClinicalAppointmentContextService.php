<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DomainException;

final class ClinicalAppointmentContextService
{
    public function __construct(private ?BaseConnection $db = null)
    {
        $this->db ??= Database::connect();
    }

    public function resolve(int $clinicId, int $patientId, mixed $appointmentId): ?array
    {
        if ($appointmentId === null || $appointmentId === '') {
            return null;
        }

        if ($clinicId <= 0 || $patientId <= 0 || ClinicSchedulingSettings::positiveInt($appointmentId) === null) {
            throw new DomainException('Invalid appointment context.');
        }

        $appointment = (new AppointmentEffectiveSchedule($this->db))->builder()
            ->where('clinic_id', $clinicId)
            ->where('patient_id', $patientId)
            ->where('id', (int) $appointmentId)
            ->get()
            ->getRowArray();

        if (!$appointment) {
            throw new DomainException('Appointment context does not match the active clinic and patient.');
        }

        return $appointment;
    }

    /** Called within the clinical write transaction. Never infer a doctor from the actor or payee. */
    public function attribution(int $clinicId, int $patientId, ?array $visit, array $input): array
    {
        $revision = null;
        if ($visit) {
            $locked = $this->db->query('SELECT id, provider_user_id FROM appointments
                WHERE clinic_id = ? AND patient_id = ? AND id = ? FOR UPDATE',
                [$clinicId, $patientId, $visit['id']])->getRowArray();
            if (!$locked) throw new DomainException(lang('DoctorScheduleSettings.changedVisit'));
            $head = $this->db->query('SELECT revision, provider_user_id FROM appointment_schedule_amendments
                WHERE clinic_id = ? AND appointment_id = ? ORDER BY revision DESC LIMIT 1 FOR UPDATE',
                [$clinicId, $visit['id']])->getRowArray();
            $revision = (int) ($head['revision'] ?? 0);
            if (!is_scalar($input['source_schedule_revision'] ?? null) || (string) $input['source_schedule_revision'] !== (string) $revision
                || !is_scalar($input['source_provider_user_id'] ?? null)
                || (string) $input['source_provider_user_id'] !== (string) (int) ($head ?? $locked)['provider_user_id']
                || (int) ($head ?? $locked)['provider_user_id'] !== (int) $visit['provider_user_id']) {
                throw new DomainException(lang('DoctorScheduleSettings.changedVisit'));
            }
        }
        $raw = $input['treating_user_id'] ?? $visit['provider_user_id'] ?? null;
        if ($raw === null || $raw === '') {
            if (!empty($visit['provider_user_id'])) throw new DomainException(lang('DoctorScheduleSettings.invalidDoctor'));
            return $visit ? ['source_schedule_revision' => $revision] : [];
        }
        $id = ClinicSchedulingSettings::positiveInt($raw);
        $doctor = $id ? (new ProviderDirectoryService($this->db))->findBookable($clinicId, $id, true) : null;
        if (!$doctor) throw new DomainException(lang('DoctorScheduleSettings.invalidDoctor'));
        return ['treating_user_id' => $id, 'treating_name_snapshot' => $doctor['name'], 'source_schedule_revision' => $revision];
    }

    public function insert(\CodeIgniter\Model $model, int $clinicId, array $row, ?array $visit, array $input)
    {
        if (!$visit && ($input['treating_user_id'] ?? '') === '') {
            return $model->insert($row);
        }
        if (!$this->db->transBegin()) throw new DomainException(lang('DoctorScheduleSettings.saveFailed'));
        try {
            $row += $this->attribution($clinicId, (int) $row['patient_id'], $visit, $input);
            $id = $model->insert($row);
            if (!$id || !$this->db->transStatus() || !$this->db->transCommit()) {
                $this->db->transRollback();
                return false;
            }
            return $id;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }
}
