<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DomainException;

final class AppointmentCheckoutService
{
    public function __construct(
        private ?BaseConnection $db = null,
        private ?MoneyTrailService $moneyTrail = null
    ) {
        $this->db ??= Database::connect();
        $this->moneyTrail ??= new MoneyTrailService($this->db);
    }

    /** Derive visit settlement state from per-invoice facts without summing across units. */
    public static function settlementState(array $summary): string
    {
        if (array_key_exists('has_positive_invoice_balance', $summary)) {
            $hasPositiveBalance = !empty($summary['has_positive_invoice_balance']);
            $hasUnverifiedInvoice = !empty($summary['has_unverified_invoice_balance'])
                || !empty($summary['has_unverified_invoice_total']);
            $hasPositiveInvoiceTotal = !empty($summary['has_positive_invoice_total']);
            return $hasPositiveBalance
                ? 'balance_due'
                : ($hasUnverifiedInvoice
                    ? 'needs_review'
                    : ($hasPositiveInvoiceTotal ? 'settled' : 'no_invoice'));
        }
        $hasUnknownCharged = array_key_exists('charged', $summary) && $summary['charged'] === null;
        $hasUnknownBalance = array_key_exists('balance_due', $summary) && $summary['balance_due'] === null;
        $balanceDue = is_numeric($summary['balance_due'] ?? null) ? (float) $summary['balance_due'] : 0.0;
        return $balanceDue > 0.009
            ? 'balance_due'
            : (($hasUnknownCharged || $hasUnknownBalance)
                ? 'needs_review'
                : ((float) ($summary['charged'] ?? 0) <= 0 ? 'no_invoice' : 'settled'));
    }

    public function review(int $clinicId, int $appointmentId): array
    {
        if ($clinicId <= 0 || $appointmentId <= 0) {
            throw new DomainException('Clinic and appointment are required.');
        }

        $appointment = $this->db->table('appointments')
            ->where('clinic_id', $clinicId)
            ->where('id', $appointmentId)
            ->get()
            ->getRowArray();
        if (!$appointment) {
            throw new DomainException('Appointment not found in the active clinic.');
        }

        $patientId = (int) ($appointment['patient_id'] ?? 0);
        $appointmentDate = substr((string) ($appointment['appointment_date'] ?? ''), 0, 10);
        if ($patientId <= 0 || $appointmentDate === '') {
            throw new DomainException('Appointment patient and date are required for checkout review.');
        }

        $examinationCandidates = $this->db->table('examinations e')
            ->select(ExaminationError::predicate($this->db, 'e.clinic_id', 'e.id') . ' AS entered_in_error', false)
            ->select('e.*, u.first_name AS doctor_first_name, u.last_name AS doctor_last_name')
            ->join('users u', 'u.id = e.created_by', 'left')
            ->where('e.clinic_id', $clinicId)
            ->where('e.patient_id', $patientId)
            ->where('e.deleted_at', null)
            ->groupStart()
            ->where('e.appointment_id', $appointmentId)
            ->orWhere('DATE(e.examination_date)', $appointmentDate)
            ->groupEnd()
            ->orderBy('e.examination_date', 'DESC')
            ->orderBy('e.id', 'DESC')
            ->get()
            ->getResultArray();

        $hasProcedureTable = $this->db->tableExists('clinical_procedures');
        $explicitProcedures = $hasProcedureTable
            ? $this->db->table('clinical_procedures')
                ->select('clinical_procedures.*')
                ->select(ExaminationError::predicate($this->db, 'clinical_procedures.clinic_id', 'clinical_procedures.examination_id') . ' AS entered_in_error', false)
                ->where('clinic_id', $clinicId)
                ->where('patient_id', $patientId)
                ->where('appointment_id', $appointmentId)
                ->orderBy('id', 'DESC')
                ->get()
                ->getResultArray()
            : [];
        $explicitProcedureExaminationIds = array_values(array_unique(array_filter(array_map(
            static fn(array $row): int => (int) ($row['examination_id'] ?? 0),
            $explicitProcedures
        ))));
        $hasExplicitLink = $explicitProcedures !== [] || array_filter(
            $examinationCandidates,
            static fn(array $row): bool => (int) ($row['appointment_id'] ?? 0) === $appointmentId
        ) !== [];
        $examinations = $hasExplicitLink
            ? array_values(array_filter(
                $examinationCandidates,
                static fn(array $row): bool => (int) ($row['appointment_id'] ?? 0) === $appointmentId
                    || in_array((int) ($row['id'] ?? 0), $explicitProcedureExaminationIds, true)
            ))
            : $examinationCandidates;
        $examinationIds = $this->ids($examinations);
        // Keep links to historical work for billing, but only open a current exam.
        $examinations = array_values(array_filter($examinations, static fn(array $row): bool =>
            empty($row['entered_in_error']) && in_array($row['status'], \App\Models\ExaminationModel::VISIT_STATUSES, true)
        ));
        $explicitTreatmentIds = array_values(array_unique(array_filter(array_map(
            static fn(array $row): int => (int) ($row['treatment_id'] ?? 0),
            $explicitProcedures
        ))));

        $treatmentBuilder = $this->db->table('treatments')
            ->select('treatments.*')
            ->select(ExaminationError::predicate($this->db, 'treatments.clinic_id', 'treatments.examination_id') . ' AS entered_in_error', false)
            ->where('clinic_id', $clinicId)
            ->where('patient_id', $patientId);
        if ($examinationIds !== [] || $explicitTreatmentIds !== []) {
            $treatmentBuilder->groupStart();
            if ($examinationIds !== []) {
                $treatmentBuilder->whereIn('examination_id', $examinationIds);
            }
            if ($explicitTreatmentIds !== []) {
                if ($examinationIds !== []) {
                    $treatmentBuilder->orWhereIn('id', $explicitTreatmentIds);
                } else {
                    $treatmentBuilder->whereIn('id', $explicitTreatmentIds);
                }
            }
            $treatmentBuilder->groupEnd();
            $treatments = $treatmentBuilder
                ->orderBy('start_date', 'DESC')
                ->orderBy('id', 'DESC')
                ->get()
                ->getResultArray();
        } else {
            $treatments = [];
        }
        $treatmentIds = $this->ids($treatments);

        $procedures = $explicitProcedures;
        if ($hasProcedureTable && $treatmentIds !== []) {
            $procedureRows = $this->db->table('clinical_procedures')
                ->select('clinical_procedures.*')
                ->select(ExaminationError::predicate($this->db, 'clinical_procedures.clinic_id', 'clinical_procedures.examination_id') . ' AS entered_in_error', false)
                ->where('clinic_id', $clinicId)
                ->where('patient_id', $patientId)
                ->whereIn('treatment_id', $treatmentIds)
                ->orderBy('id', 'DESC')
                ->get()
                ->getResultArray();
            $procedures = $this->uniqueRows(array_merge($procedures, $procedureRows));
        }

        // Keep all historical IDs for settlement, including work on the corrected exam.
        $inactive = array_column(array_filter($treatments, static fn($t) => !empty($t['entered_in_error']) || !empty($t['deleted_at'])), 'id', 'id');
        $treatments = array_values(array_filter($treatments, static fn($t) => !isset($inactive[$t['id']])));
        $procedures = array_values(array_filter($procedures, static fn($p) =>
            empty($p['entered_in_error']) && !isset($inactive[$p['treatment_id'] ?? 0])
        ));

        $chargeLineIds = [];
        if ($this->db->tableExists('clinical_charge_lines')) {
            $chargeBuilder = $this->db->table('clinical_charge_lines c')
                ->select('id')
                ->where('clinic_id', $clinicId)
                ->where('patient_id', $patientId)
                ->groupStart()
                ->where('appointment_id', $appointmentId);
            if ($examinationIds !== []) {
                $chargeBuilder->orWhereIn('examination_id', $examinationIds);
                ExaminationError::orExamSource($chargeBuilder, $examinationIds);
            }
            if ($treatmentIds !== []) {
                $chargeBuilder->orWhereIn('treatment_id', $treatmentIds);
            }
            $chargeLineIds = array_map(
                static fn(array $row): int => (int) $row['id'],
                $chargeBuilder->groupEnd()->get()->getResultArray()
            );
        }

        $trail = $this->moneyTrail->forChargeLines($clinicId, $chargeLineIds, 'appointment_checkout', $patientId);
        $invoiceableChargeLines = array_values(array_filter(
            $trail['charge_lines'] ?? [],
            static fn(array $row): bool => \App\Models\ClinicalChargeLineModel::isInvoiceable($row)
        ));
        $invoiceCurrency = ClinicalChargeLineService::invoiceCurrency($invoiceableChargeLines);

        $openProcedureStatuses = ['proposed', 'presented', 'accepted', 'scheduled', 'in_progress'];
        $openProcedureCount = count(array_filter(
            $procedures,
            static fn(array $row): bool => in_array((string) ($row['status'] ?? ''), $openProcedureStatuses, true)
        ));
        $legacyOpenTreatmentCount = count(array_filter(
            $treatments,
            static fn(array $row): bool => (string) ($row['status'] ?? '') !== 'completed'
        ));
        $summary = $trail['summary'] ?? [];
        $billing = 'not_captured';
        foreach ($trail['charge_lines'] ?? [] as $line) {
            if (!empty($line['entered_in_error']) && empty($line['finance_id']) && $line['status'] !== 'invoiced') {
                continue;
            }
            if (!empty($line['charge_conflict']) || (!empty($line['finance_id']) && empty($line['matched_invoice']))
                || (($line['status'] ?? '') === 'invoiced' && empty($line['finance_id']))) {
                $billing = 'needs_review';
                break;
            }
            if (\App\Models\ClinicalChargeLineModel::isOpen($line)) {
                $billing = 'captured';
            } elseif ($billing === 'not_captured' && !empty($line['finance_id'])) {
                $billing = 'invoiced';
            }
        }
        $settlementState = self::settlementState($summary);

        return [
            'appointment' => $appointment,
            'link_basis' => $hasExplicitLink ? 'explicit' : 'patient_date_context',
            'examinations' => $examinations,
            'treatments' => $treatments,
            'procedures' => $procedures,
            'money_trail' => $trail,
            'summary' => $summary,
            'invoiceable_charge_lines' => $invoiceableChargeLines,
            'invoiceable_charge_line_ids' => $this->ids($invoiceableChargeLines),
            'invoiceable_currency' => $invoiceCurrency,
            'has_mixed_invoiceable_currencies' => count(array_unique(array_column($invoiceableChargeLines, 'currency'))) > 1,
            'clinical_state' => $procedures === [] && $treatments === []
                ? 'not_recorded'
                : (($openProcedureCount > 0 || ($procedures === [] && $legacyOpenTreatmentCount > 0)) ? 'needs_review' : 'reviewed'),
            'billing_state' => $invoiceableChargeLines && $billing !== 'needs_review' ? 'ready_to_invoice' : $billing,
            'settlement_state' => $settlementState,
            'open_procedure_count' => $openProcedureCount,
            'legacy_open_treatment_count' => $legacyOpenTreatmentCount,
        ];
    }

    private function ids(array $rows): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn(array $row): int => (int) ($row['id'] ?? 0),
            $rows
        ))));
    }

    private function uniqueRows(array $rows): array
    {
        $unique = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $unique[$id] = $row;
            }
        }

        return array_values($unique);
    }
}
