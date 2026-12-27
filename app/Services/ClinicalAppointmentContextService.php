<?php

namespace App\Services;

use App\Libraries\ClinicalFormRetry;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DomainException;

class ClinicalAppointmentContextService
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

        if (!$appointment || AppointmentEffectiveSchedule::needsChair($appointment)) {
            throw new DomainException('Appointment context does not match the active clinic and patient.');
        }

        if (!isset($appointment['schedule_revision'])) {
            if (config('ClinicOperations')->linkedScheduleAmendments) {
                throw new DomainException(lang('DoctorScheduleSettings.changedVisit'));
            }
            $appointment['schedule_revision'] = 0;
        }
        return $appointment;
    }

    private function table(string $name): string
    {
        return $this->db->escapeIdentifiers($this->db->prefixTable($name));
    }

    /** Called within the clinical write transaction. Never infer a doctor from the actor or payee. */
    public function attribution(int $clinicId, int $patientId, ?array $visit, array $input): array
    {
        $revision = null;
        if ($visit) {
            $result = $this->db->query('SELECT * FROM '.$this->table('appointments').'
                WHERE clinic_id = ? AND patient_id = ? AND id = ? FOR UPDATE',
                [$clinicId, $patientId, $visit['id']]);
            $locked = $result ? $result->getRowArray() : null;
            if (!$locked || AppointmentEffectiveSchedule::needsChair($locked)) throw new DomainException(lang('DoctorScheduleSettings.changedVisit'));
            $head = null;
            if ((new AppointmentEffectiveSchedule($this->db))->ready()) {
                $result = $this->db->query('SELECT revision, provider_user_id FROM '.$this->table('appointment_schedule_amendments').'
                    WHERE clinic_id = ? AND appointment_id = ? ORDER BY revision DESC LIMIT 1 FOR UPDATE',
                    [$clinicId, $visit['id']]);
                if (!$result) throw new DomainException(lang('DoctorScheduleSettings.changedVisit'));
                $head = $result->getRowArray();
            } elseif (config('ClinicOperations')->linkedScheduleAmendments) {
                throw new DomainException(lang('DoctorScheduleSettings.changedVisit'));
            }
            $revision = (int) ($head['revision'] ?? 0);
            if (!is_scalar($input['source_schedule_revision'] ?? null) || (string) $input['source_schedule_revision'] !== (string) $revision
                || !is_scalar($input['source_provider_user_id'] ?? null)
                || (string) $input['source_provider_user_id'] !== (string) (int) ($head ?? $locked)['provider_user_id']
                || (int) ($head ?? $locked)['provider_user_id'] !== (int) $visit['provider_user_id']) {
                throw new DomainException(lang('DoctorScheduleSettings.changedVisit'));
            }
        }
        $raw = $input['treating_user_id'] ?? $visit['provider_user_id'] ?? null;
        $id = ClinicSchedulingSettings::positiveInt($raw);
        $doctor = $id ? (new ProviderDirectoryService($this->db))->findBookable($clinicId, $id, true) : null;
        if (!$doctor) throw new DomainException(lang('DoctorScheduleSettings.invalidDoctor'));
        return ['treating_user_id' => $id, 'treating_name_snapshot' => $doctor['name'], 'source_schedule_revision' => $revision];
    }

    public function billed(int $clinic, string $kind, int $id, bool $lock = false): bool
    {
        if ($kind === 'prescription') return false;
        $column = match ($kind) {
            'examination' => 'examination_id',
            'treatment' => 'treatment_id',
        };
        $suffix = $lock ? ' FOR UPDATE' : '';
        if ($this->db->query("SELECT id FROM ".$this->table('clinical_charge_lines')." WHERE clinic_id=? AND $column=?
            AND (finance_id IS NOT NULL OR status='invoiced') LIMIT 1$suffix", [$clinic, $id])->getRowArray()) return true;
        return $kind === 'examination' && $this->db->query("SELECT id FROM ".$this->table('finances')."
            WHERE clinic_id=? AND examination_id=? LIMIT 1$suffix", [$clinic, $id])->getRowArray() !== null;
    }

    /** Called after locking the clinic, both patients and the current treatment. */
    public function assertTreatmentPatientChange(int $clinic, int $id): void
    {
        if (!$this->db->transDepth || !TreatmentStock::historyAvailable($this->db)) {
            throw new DomainException(lang('Treatment.historyUnknown'));
        }
        if ($this->billed($clinic, 'treatment', $id, true)
            || $this->db->query('SELECT id FROM '.$this->table('inventory_usage').' WHERE clinic_id=? AND treatment_id=? LIMIT 1 FOR UPDATE NOWAIT',
                [$clinic, $id])->getRowArray()) {
            throw new DomainException(lang('Treatment.patientLinked'));
        }
    }

    /** Parent record is locked by its normal update writer. Preserve unknown and retired clinicians. */
    public function correction(int $clinic, string $kind, int $id, array $locked, array $input, bool $completedAmendment = false): array
    {
        // Re-check the identity displayed on the form after acquiring the writer lock.
        // A legacy form without that evidence can still update its existing patient.
        if (array_key_exists('patient_id', $input) && !ClinicalFormRetry::matchesPatient($locked, $input)) {
            throw new DomainException(lang('DoctorScheduleSettings.changedVisit'));
        }
        if (!array_key_exists('treating_user_id', $input) && !array_key_exists('original_treating_user_id', $input)) return [];
        if (!$this->db->transDepth || !ClinicalFormRetry::matchesDoctor($locked, $input)) {
            throw new DomainException(lang('DoctorScheduleSettings.changedDoctor'));
        }
        if (ClinicalFormRetry::keepsDoctor($locked, $input)) return [];
        $old = (int) ($locked['treating_user_id'] ?? 0);
        // Only the versioned completed-care writer may correct clinical attribution after billing.
        // Charge and payout snapshots continue to identify the original financial agreement.
        if ($this->billed($clinic, $kind, $id, true)
            && !($completedAmendment && $kind === 'treatment' && $locked['status'] === 'completed'
                && $this->db->tableExists('clinical_versions'))) {
            throw new DomainException(lang('DoctorScheduleSettings.billedDoctor'));
        }
        $change = $this->attribution($clinic, (int) $locked['patient_id'], null, $input);
        unset($change['source_schedule_revision']);
        $new = $change['treating_user_id'];
        if ($kind === 'treatment' && !$this->db->table('clinical_procedures')
            ->where(['clinic_id'=>$clinic, 'treatment_id'=>$id])->update([
                'provider_type'=>'user', 'provider_user_id'=>$new, 'provider_name_snapshot'=>$change['treating_name_snapshot'],
            ])) throw new DomainException(lang('DoctorScheduleSettings.clinicalFailure'));
        $logger = new ActivityLogger(new \App\Models\ActivityLogModel($this->db));
        if (!$logger->logCustomActivity('update', $kind, $id, "Treating doctor #$old → #$new")) {
            throw new DomainException(lang('DoctorScheduleSettings.clinicalFailure'));
        }
        return $change;
    }

    public function insert(\CodeIgniter\Model $model, int $clinicId, array $row, ?array $visit, array $input, ?int $copyFrom = null, ?callable $audit = null)
    {
        if ($model->db !== $this->db || $this->db->transDepth || !$this->db->transStatus() || !$this->db->transBegin()) {
            throw new DomainException(lang('DoctorScheduleSettings.clinicalFailure'));
        }
        try {
            PatientWriteLock::acquire($this->db, $clinicId, (int) $row['patient_id']);
            if ($copyFrom !== null) {
                (new ExaminationNoteGovernanceService($this->db))->assertCopySource($clinicId, $copyFrom, (int) $row['patient_id']);
            }
            $row += $this->attribution($clinicId, (int) $row['patient_id'], $visit, $input);
            if ($visit && $model instanceof \App\Models\ExaminationModel && $this->db->query(
                $this->db->table('examinations e')->select('id')
                    ->where(['clinic_id' => $clinicId, 'patient_id' => $row['patient_id'], 'appointment_id' => $visit['id'], 'deleted_at' => null])
                    ->where('NOT ' . ExaminationError::predicate($this->db, 'e.clinic_id', 'e.id', true), null, false)
                    ->whereIn('status', $model::VISIT_STATUSES)->limit(1)->getCompiledSelect() . ' FOR UPDATE'
            )->getRowArray()) {
                throw new DomainException(lang('DoctorScheduleSettings.existingExam'));
            }
            $id = $model->insert($row);
            if (!$id || ($audit && !$audit($id)) || (int) $this->db->transDepth !== 1
                || !$this->db->transStatus() || !$this->db->transCommit()) {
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
