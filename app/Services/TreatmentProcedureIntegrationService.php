<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DomainException;
use RuntimeException;

final class TreatmentProcedureIntegrationService
{
    public function __construct(
        private ?BaseConnection $db = null,
        private ?ClinicalProcedureLifecycleService $lifecycle = null
    ) {
        $this->db ??= Database::connect();
        $this->lifecycle ??= new ClinicalProcedureLifecycleService($this->db);
    }

    public function getForTreatment(int $clinicId, int $treatmentId): ?array
    {
        $row = $this->db->table('clinical_procedures')
            ->where('clinic_id', $clinicId)
            ->where('treatment_id', $treatmentId)
            ->get()
            ->getRowArray();

        return $row ?: null;
    }

    public function createForTreatment(
        int $clinicId,
        array $treatment,
        string $intent,
        int $actorId,
        ?array $chargeLine = null,
        ?int $appointmentId = null
    ): array {
        $this->assertTreatmentContext($clinicId, $treatment, $actorId);
        if (!in_array($intent, ['planned', 'start_now'], true)) {
            throw new DomainException('Invalid treatment lifecycle intent.');
        }

        $existing = $this->getForTreatment($clinicId, (int) ($treatment['id'] ?? 0));
        if ($existing) {
            throw new DomainException('This treatment is already linked to a procedure.');
        }

        $providerType = empty($treatment['treating_user_id']) ? 'none' : 'user';
        $procedure = $this->lifecycle->create($clinicId, [
            'patient_id' => (int) ($treatment['patient_id'] ?? 0),
            'appointment_id' => $appointmentId,
            'examination_id' => !empty($treatment['examination_id']) ? (int) $treatment['examination_id'] : null,
            'treatment_id' => (int) ($treatment['id'] ?? 0),
            'clinical_charge_line_id' => !empty($chargeLine['id']) ? (int) $chargeLine['id'] : null,
            'provider_type' => $providerType,
            'provider_user_id' => $treatment['treating_user_id'] ?? null,
            'provider_name_snapshot' => $treatment['treating_name_snapshot'] ?? null,
            'procedure_code' => (string) ($chargeLine['procedure_code'] ?? ''),
            'procedure_name' => (string) ($treatment['treatment_name'] ?? $chargeLine['procedure_name'] ?? 'Treatment'),
            'tooth_numbers' => (string) ($treatment['tooth_numbers'] ?? $treatment['tooth_number'] ?? ''),
        ], $actorId);

        if ((int) $procedure['treatment_id'] !== (int) $treatment['id']
            || (int) $procedure['patient_id'] !== (int) $treatment['patient_id']
            || (int) $procedure['clinical_charge_line_id'] !== (int) ($chargeLine['id'] ?? 0)) {
            throw new RuntimeException('Procedure linkage could not be verified.');
        }

        if ($intent === 'start_now') {
            $procedure = $this->lifecycle->transition($clinicId, (int) $procedure['id'], 'accepted', $actorId);
            $procedure = $this->lifecycle->transition($clinicId, (int) $procedure['id'], 'in_progress', $actorId);
        }

        return $procedure;
    }

    public function linkChargeLine(
        int $clinicId,
        int $treatmentId,
        ?array $chargeLine,
        int $actorId
    ): ?array {
        if ($clinicId <= 0 || $treatmentId <= 0 || $actorId <= 0) {
            throw new DomainException('Clinic, treatment, and actor are required.');
        }

        $procedure = $this->getForTreatment($clinicId, $treatmentId);
        if (!$procedure || empty($chargeLine['id'])) {
            return $procedure;
        }

        if ((int) ($chargeLine['clinic_id'] ?? 0) !== $clinicId
            || (int) ($chargeLine['patient_id'] ?? 0) !== (int) $procedure['patient_id']
            || (int) ($chargeLine['treatment_id'] ?? 0) !== $treatmentId) {
            throw new DomainException('Charge line does not match the linked treatment procedure.');
        }

        $currentChargeId = (int) ($procedure['clinical_charge_line_id'] ?? 0);
        $chargeLineId = (int) $chargeLine['id'];
        if ($currentChargeId > 0 && $currentChargeId !== $chargeLineId) {
            throw new DomainException('The procedure is already linked to another charge line.');
        }

        if ($currentChargeId === 0) {
            $changes = [
                'clinical_charge_line_id' => $chargeLineId,
                'updated_by' => $actorId,
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            $ok = $this->db->table('clinical_procedures')
                ->where('clinic_id', $clinicId)
                ->where('id', (int) $procedure['id'])
                ->where('treatment_id', $treatmentId)
                ->where('clinical_charge_line_id', null)
                ->update($changes);
            if (!$ok) {
                throw new RuntimeException('Procedure update failed.');
            }
        } else {
            $changes = ['clinical_charge_line_id' => $chargeLineId];
        }

        return $this->verifyChanges($clinicId, $procedure, $changes);
    }

    public function syncTreatment(int $clinicId, array $treatment, int $actorId, ?array $amended = null): ?array
    {
        $this->assertTreatmentContext($clinicId, $treatment, $actorId);
        $treatmentId = (int) ($treatment['id'] ?? 0);
        $procedure = $this->getForTreatment($clinicId, $treatmentId);
        if (!$procedure) {
            return null;
        }

        if ((int) ($treatment['clinic_id'] ?? 0) !== $clinicId
            || (int) ($treatment['patient_id'] ?? 0) !== (int) $procedure['patient_id']) {
            throw new DomainException('A linked treatment procedure cannot be moved to another patient or clinic.');
        }

        $changes = [
            'examination_id' => !empty($treatment['examination_id']) ? (int) $treatment['examination_id'] : null,
            'procedure_name' => (string) ($treatment['treatment_name'] ?? $procedure['procedure_name']),
            'tooth_numbers' => !empty($treatment['tooth_number']) ? (string) $treatment['tooth_number'] : null,
            'updated_by' => $actorId,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        if ($amended !== null) {
            // Never overwrite a historical procedure field the clinician did not change.
            unset($changes['examination_id']);
            if (!isset($amended['treatment_name'])) unset($changes['procedure_name']);
            if (!array_key_exists('tooth_number', $amended)) unset($changes['tooth_numbers']);
        }
        $ok = $this->db->table('clinical_procedures')
            ->where('clinic_id', $clinicId)
            ->where('id', (int) $procedure['id'])
            ->where('treatment_id', $treatmentId)
            ->update($changes);
        if (!$ok) {
            throw new RuntimeException('Procedure update failed.');
        }

        return $this->verifyChanges($clinicId, $procedure, $changes);
    }

    private function verifyChanges(int $clinicId, array $procedure, array $changes): array
    {
        $saved = $this->getForTreatment($clinicId, (int) $procedure['treatment_id']);
        foreach ($changes + array_intersect_key($procedure, array_flip(['id', 'patient_id', 'clinical_charge_line_id'])) as $field => $value) {
            if (!$saved || !array_key_exists($field, $saved) || (string) $saved[$field] !== (string) $value) {
                throw new RuntimeException('Procedure update could not be verified.');
            }
        }
        return $saved;
    }

    /** Caller must already hold the treatment row in the same transaction. */
    public function lockedForTreatment(int $clinicId, int $treatmentId): ?array
    {
        if (!$this->db->transDepth || $clinicId <= 0 || $treatmentId <= 0) {
            throw new DomainException('A treatment transaction is required.');
        }
        $table = $this->db->escapeIdentifiers($this->db->prefixTable('clinical_procedures'));
        $rows = $this->db->query("SELECT * FROM $table WHERE clinic_id=? AND treatment_id=? LIMIT 2 FOR UPDATE NOWAIT",
            [$clinicId, $treatmentId])->getResultArray();
        if (count($rows) > 1) {
            throw new DomainException('Ambiguous treatment procedure.');
        }
        return $rows[0] ?? null;
    }

    public function completeForTreatment(
        int $clinicId, int $treatmentId, int $actorId, bool $verifyOnly = false, ?callable $review = null
    ): ?array {
        if ($clinicId <= 0 || $treatmentId <= 0 || $actorId <= 0) {
            throw new DomainException('Clinic, treatment, and actor are required.');
        }

        return ClinicalWriteTransaction::run($this->db, function () use ($clinicId, $treatmentId, $actorId, $verifyOnly, $review) {
            $procedure = $this->lockedForTreatment($clinicId, $treatmentId);
            if ($review) $review($procedure);
            if ($verifyOnly) {
                // A legacy treatment may have no procedure. Never advance one on a repeated completion.
                if ($procedure && $procedure['status'] !== 'completed') {
                    throw new DomainException('Treatment completion conflicts with its procedure.');
                }
                return $procedure;
            }
            return $this->completeLockedProcedure($clinicId, $actorId, $procedure);
        });
    }

    private function completeLockedProcedure(int $clinicId, int $actorId, ?array $procedure): ?array
    {
        if (!$procedure) {
            return null;
        }

        $status = (string) $procedure['status'];
        if ($status === 'completed') {
            return $procedure;
        }
        if (in_array($status, ['rejected', 'referred', 'cancelled'], true)) {
            throw new DomainException('A closed procedure cannot be completed.');
        }

        if (in_array($status, ['proposed', 'presented'], true)) {
            $procedure = $this->lifecycle->transition($clinicId, (int) $procedure['id'], 'accepted', $actorId);
            $status = 'accepted';
        }
        if (in_array($status, ['accepted', 'scheduled'], true)) {
            $procedure = $this->lifecycle->transition($clinicId, (int) $procedure['id'], 'in_progress', $actorId);
        }

        return $this->lifecycle->transition($clinicId, (int) $procedure['id'], 'completed', $actorId);
    }

    public function acceptForTreatment(int $clinicId, int $treatmentId, int $actorId): array
    {
        $procedure = $this->getForTreatment($clinicId, $treatmentId);
        if (!$procedure) {
            throw new DomainException('Treatment procedure was not found in the active clinic.');
        }

        $status = (string) ($procedure['status'] ?? '');
        if ($status === 'accepted') {
            return $procedure;
        }
        if (!in_array($status, ['proposed', 'presented'], true)) {
            throw new DomainException('Only proposed or presented treatment work can be accepted.');
        }

        return $this->lifecycle->transition($clinicId, (int) $procedure['id'], 'accepted', $actorId);
    }

    public function scheduleAcceptedProcedure(
        int $clinicId,
        int $procedureId,
        int $appointmentId,
        int $patientId,
        int $actorId
    ): array {
        $procedure = $this->db->table('clinical_procedures')
            ->where('clinic_id', $clinicId)
            ->where('id', $procedureId)
            ->where('patient_id', $patientId)
            ->get()
            ->getRowArray();
        if (!$procedure || (string) ($procedure['status'] ?? '') !== 'accepted') {
            throw new DomainException('Accepted treatment work was not found for this patient.');
        }
        if (ExaminationError::blocked($this->db, $clinicId, (int)($procedure['examination_id'] ?? 0))
            || (!empty($procedure['treatment_id']) && ExaminationError::treatmentBlocked($this->db, $clinicId, (int)$procedure['treatment_id'], true))) {
            throw new DomainException(lang('Studio.recordNeedsReview'));
        }
        if (!empty($procedure['scheduled_appointment_id'])) {
            throw new DomainException('This treatment work already has a scheduled appointment.');
        }

        $appointment = (new AppointmentEffectiveSchedule($this->db))->builder()
            ->where('clinic_id', $clinicId)
            ->where('id', $appointmentId)
            ->where('patient_id', $patientId)
            ->get()
            ->getRowArray();
        if (!$appointment) {
            throw new DomainException('Scheduled appointment was not found for this patient.');
        }

        $tz = (new ClinicSchedulingSettings($this->db))->timezone($clinicId);
        if (!ClinicTemporalPolicyService::isUpcoming(
            (string) ($appointment['appointment_date'] ?? ''),
            (string) ($appointment['appointment_time'] ?? ''),
            max(1, (int) ($appointment['duration'] ?? 30)),
            $tz
        )) {
            throw new DomainException('Accepted treatment work can only be scheduled for an upcoming appointment.');
        }

        $this->db->table('clinical_procedures')
            ->where('clinic_id', $clinicId)
            ->where('id', $procedureId)
            ->where('status', 'accepted')
            ->where('scheduled_appointment_id', null)
            ->update([
                'scheduled_appointment_id' => $appointmentId,
                'updated_by' => $actorId,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        if ($this->db->affectedRows() !== 1) {
            throw new RuntimeException('Treatment scheduling context changed; reload and try again.');
        }

        return $this->lifecycle->transition($clinicId, $procedureId, 'scheduled', $actorId);
    }

    private function assertTreatmentContext(int $clinicId, array $treatment, int $actorId): void
    {
        if ($clinicId <= 0
            || $actorId <= 0
            || (int) ($treatment['id'] ?? 0) <= 0
            || (int) ($treatment['clinic_id'] ?? 0) !== $clinicId
            || (int) ($treatment['patient_id'] ?? 0) <= 0) {
            throw new DomainException('Invalid treatment procedure context.');
        }
    }
}
