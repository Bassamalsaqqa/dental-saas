<?php

namespace App\Services;

use App\Models\ProviderPayoutModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

class MoneyTrailService
{
    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    public function forPatient(int $clinicId, int $patientId): array
    {
        $financeRows = $this->financeRows($clinicId, ['f.patient_id' => $patientId]);
        $financeIds = $this->ids($financeRows);

        return $this->buildTrail(
            $this->chargeLineRows($clinicId, ['ccl.patient_id' => $patientId]),
            $financeRows,
            $this->paymentRows($clinicId, $financeIds, withCreator: true),
            $this->providerPayoutRows($clinicId, ['pp.patient_id' => $patientId], $financeIds),
            $this->inventoryUsageRowsForPatient($clinicId, $patientId),
            'patient'
        );
    }

    /** Existing patient finance-tab projection, reusing already projected trail rows. */
    public static function patientFinanceRows(array $trail): array
    {
        $rows = array_values(array_filter($trail['finance_rows'] ?? [], static fn (array $row): bool => ($row['expense_category'] ?? null) !== 'inventory_cogs'));
        usort($rows, static function (array $left, array $right): int {
            foreach (['transaction_date', 'created_at'] as $field) {
                $a = $left[$field] ?? null;
                $b = $right[$field] ?? null;
                if ($a === $b) { continue; }
                if ($a === null) { return 1; }
                if ($b === null) { return -1; }
                $order = strcmp((string) $b, (string) $a);
                if ($order !== 0) { return $order; }
            }
            // Stable identity only resolves formerly unspecified database ties.
            return (int) ($right['id'] ?? 0) <=> (int) ($left['id'] ?? 0);
        });
        return $rows;
    }

    public function forExamination(int $clinicId, int $examinationId): array
    {
        $financeRows = $this->financeRows($clinicId, ['f.examination_id' => $examinationId]);
        $financeIds = $this->ids($financeRows);

        return $this->buildTrail(
            $this->chargeLineRows($clinicId, ['ccl.examination_id' => $examinationId]),
            $financeRows,
            $this->paymentRows($clinicId, $financeIds),
            $this->providerPayoutRows($clinicId, [], $financeIds),
            $this->inventoryUsageRowsForExamination($clinicId, $examinationId),
            'examination'
        );
    }

    public function forTreatment(int $clinicId, int $treatmentId): array
    {
        $treatment = $this->db->table('treatments')
            ->where('clinic_id', $clinicId)
            ->where('id', $treatmentId)
            ->get()
            ->getRowArray();

        $financeRows = [];
        $chargeLineRows = $this->chargeLineRows($clinicId, ['ccl.treatment_id' => $treatmentId]);

        if (!empty($treatment['examination_id'])) {
            $financeRows = $this->financeRows($clinicId, ['f.examination_id' => (int) $treatment['examination_id']]);
            foreach ($financeRows as &$row) {
                $row['context_note'] = 'examination';
            }
            unset($row);
        }

        $chargeLineFinanceIds = [];
        $captured = $open = [];
        foreach ($chargeLineRows as $row) {
            $financeId = (int) ($row['finance_id'] ?? 0);
            if ($financeId > 0) {
                $chargeLineFinanceIds[] = $financeId;
            }
        }

        foreach ($this->financeRowsByIds($clinicId, $chargeLineFinanceIds) as $row) {
            $row['context_note'] = 'clinical_charge_line';
            $financeRows[] = $row;
        }

        $financeRows = $this->uniqueRowsById($financeRows);

        $financeIds = $this->ids($financeRows);

        return $this->buildTrail(
            $chargeLineRows,
            $financeRows,
            $this->paymentRows($clinicId, $financeIds),
            $this->providerPayoutRows($clinicId, [], $financeIds),
            $this->inventoryUsageRowsForTreatment($clinicId, $treatmentId),
            'treatment'
        );
    }

    public function forChargeLines(int $clinicId, array $chargeLineIds, string $context = 'clinical_context'): array
    {
        $chargeLineIds = array_values(array_unique(array_filter(array_map('intval', $chargeLineIds))));
        if ($clinicId <= 0 || $chargeLineIds === []) {
            return $this->buildTrail([], [], [], [], [], $context);
        }

        $chargeLineRows = $this->chargeLineRowsByIds($clinicId, $chargeLineIds);
        $financeIds = array_values(array_unique(array_filter(array_map(
            static fn(array $row): int => (int) ($row['finance_id'] ?? 0),
            $chargeLineRows
        ))));
        $treatmentIds = array_values(array_unique(array_filter(array_map(
            static fn(array $row): int => (int) ($row['treatment_id'] ?? 0),
            $chargeLineRows
        ))));
        $financeRows = $this->financeRowsByIds($clinicId, $financeIds);

        return $this->buildTrail(
            $chargeLineRows,
            $financeRows,
            $this->paymentRows($clinicId, $financeIds),
            $this->providerPayoutRows($clinicId, [], $financeIds),
            $this->inventoryUsageRowsForTreatments($clinicId, $treatmentIds),
            $context
        );
    }

    private function financeRows(int $clinicId, array $where): array
    {
        $builder = $this->db->table('finances f')
            ->select('f.*, p.patient_id AS patient_number, p.first_name, p.last_name, e.examination_id AS examination_number')
            ->select((new FinanceBookedCurrency($this->db))->document($clinicId, 'f.id', 'f.created_at') . ' AS booked_currency', false)
            ->join('patients p', 'p.id = f.patient_id AND p.clinic_id = f.clinic_id', 'left')
            ->join('examinations e', 'e.id = f.examination_id AND e.clinic_id = f.clinic_id', 'left')
            ->where('f.clinic_id', $clinicId);

        foreach ($where as $field => $value) {
            $builder->where($field, $value);
        }

        return $builder
            ->orderBy('COALESCE(f.transaction_date, f.paid_date, DATE(f.created_at))', 'DESC', false)
            ->orderBy('f.id', 'DESC')
            ->get()
            ->getResultArray();
    }

    private function financeRowsByIds(int $clinicId, array $financeIds): array
    {
        $financeIds = array_values(array_unique(array_filter(array_map('intval', $financeIds))));
        if ($financeIds === []) {
            return [];
        }

        return $this->db->table('finances f')
            ->select('f.*, p.patient_id AS patient_number, p.first_name, p.last_name, e.examination_id AS examination_number')
            ->select((new FinanceBookedCurrency($this->db))->document($clinicId, 'f.id', 'f.created_at') . ' AS booked_currency', false)
            ->join('patients p', 'p.id = f.patient_id AND p.clinic_id = f.clinic_id', 'left')
            ->join('examinations e', 'e.id = f.examination_id AND e.clinic_id = f.clinic_id', 'left')
            ->where('f.clinic_id', $clinicId)
            ->whereIn('f.id', $financeIds)
            ->orderBy('COALESCE(f.transaction_date, f.paid_date, DATE(f.created_at))', 'DESC', false)
            ->orderBy('f.id', 'DESC')
            ->get()
            ->getResultArray();
    }

    private function chargeLineRows(int $clinicId, array $where): array
    {
        if (!$this->db->tableExists('clinical_charge_lines')) {
            return [];
        }

        $builder = $this->db->table('clinical_charge_lines ccl')
            ->select('ccl.*, p.patient_id AS patient_number, p.first_name, p.last_name, e.examination_id AS examination_number, t.treatment_id AS treatment_number, t.treatment_name, f.transaction_id')
            ->join('patients p', 'p.id = ccl.patient_id AND p.clinic_id = ccl.clinic_id', 'left')
            ->join('examinations e', 'e.id = ccl.examination_id AND e.clinic_id = ccl.clinic_id', 'left')
            ->join('treatments t', 't.id = ccl.treatment_id AND t.clinic_id = ccl.clinic_id', 'left')
            ->join('finances f', 'f.id = ccl.finance_id AND f.clinic_id = ccl.clinic_id', 'left')
            ->where('ccl.clinic_id', $clinicId);

        foreach ($where as $field => $value) {
            $builder->where($field, $value);
        }

        return $builder
            ->orderBy('ccl.charge_date', 'DESC')
            ->orderBy('ccl.id', 'DESC')
            ->get()
            ->getResultArray();
    }

    private function chargeLineRowsByIds(int $clinicId, array $chargeLineIds): array
    {
        if (!$this->db->tableExists('clinical_charge_lines') || $chargeLineIds === []) {
            return [];
        }

        return $this->db->table('clinical_charge_lines ccl')
            ->select('ccl.*, p.patient_id AS patient_number, p.first_name, p.last_name, e.examination_id AS examination_number, t.treatment_id AS treatment_number, t.treatment_name, f.transaction_id')
            ->join('patients p', 'p.id = ccl.patient_id AND p.clinic_id = ccl.clinic_id', 'left')
            ->join('examinations e', 'e.id = ccl.examination_id AND e.clinic_id = ccl.clinic_id', 'left')
            ->join('treatments t', 't.id = ccl.treatment_id AND t.clinic_id = ccl.clinic_id', 'left')
            ->join('finances f', 'f.id = ccl.finance_id AND f.clinic_id = ccl.clinic_id', 'left')
            ->where('ccl.clinic_id', $clinicId)
            ->whereIn('ccl.id', $chargeLineIds)
            ->orderBy('ccl.charge_date', 'DESC')
            ->orderBy('ccl.id', 'DESC')
            ->get()
            ->getResultArray();
    }

    public function paymentRows(int $clinicId, array $financeIds, bool $withCreator = false): array
    {
        if ($financeIds === []) {
            return [];
        }

        $payments = $this->db->table('finance_payments fp');
        if ($withCreator) {
            $payments->select('u.first_name AS creator_first_name, u.last_name AS creator_last_name')
                ->join('users u', 'u.id = fp.created_by', 'left');
        }
        return $payments->select('fp.*, f.transaction_id, f.transaction_type')
            ->select((new FinanceBookedCurrency($this->db))->receipt($clinicId, 'fp') . ' AS booked_unit', false)
            ->join('finances f', 'f.id = fp.finance_id AND f.clinic_id = fp.clinic_id', 'inner')
            ->where('fp.clinic_id', $clinicId)
            ->whereIn('fp.finance_id', $financeIds)
            ->orderBy('fp.payment_date', 'DESC')
            ->orderBy('fp.id', 'DESC')
            ->get()
            ->getResultArray();
    }

    private function providerPayoutRows(int $clinicId, array $where, array $financeIds = []): array
    {
        $builder = $this->db->table('provider_payouts pp')
            ->select('pp.*, f.transaction_id, f.transaction_type, u.first_name AS provider_first_name, u.last_name AS provider_last_name')
            ->join('finances f', 'f.id = pp.finance_id AND f.clinic_id = pp.clinic_id', 'left')
            ->join('users u', ProviderPayoutModel::CLINIC_PROVIDER_JOIN, 'left', false)
            ->where('pp.clinic_id', $clinicId);

        foreach ($where as $field => $value) {
            $builder->where($field, $value);
        }

        if ($financeIds !== []) {
            $builder->whereIn('pp.finance_id', $financeIds);
        } elseif ($where === []) {
            return [];
        }

        return $builder
            ->orderBy('pp.id', 'DESC')
            ->get()
            ->getResultArray();
    }

    private function inventoryUsageRowsForPatient(int $clinicId, int $patientId): array
    {
        return $this->attachInventoryCostUnit(
            $this->db->table('inventory_usage iu')
                ->select('iu.*, t.treatment_id AS treatment_number, t.treatment_name, t.examination_id, e.examination_id AS examination_number')
                ->join('treatments t', 't.id = iu.treatment_id AND t.clinic_id = iu.clinic_id', 'inner')
                ->join('examinations e', 'e.id = t.examination_id AND e.clinic_id = t.clinic_id', 'left')
        )
            ->where('iu.clinic_id', $clinicId)
            ->where('t.patient_id', $patientId)
            ->orderBy('iu.usage_date', 'DESC')
            ->orderBy('iu.id', 'DESC')
            ->get()
            ->getResultArray();
    }

    private function inventoryUsageRowsForExamination(int $clinicId, int $examinationId): array
    {
        return $this->attachInventoryCostUnit(
            $this->db->table('inventory_usage iu')
                ->select('iu.*, t.treatment_id AS treatment_number, t.treatment_name, t.examination_id')
                ->join('treatments t', 't.id = iu.treatment_id AND t.clinic_id = iu.clinic_id', 'inner')
        )
            ->where('iu.clinic_id', $clinicId)
            ->where('t.examination_id', $examinationId)
            ->orderBy('iu.usage_date', 'DESC')
            ->orderBy('iu.id', 'DESC')
            ->get()
            ->getResultArray();
    }

    private function inventoryUsageRowsForTreatment(int $clinicId, int $treatmentId): array
    {
        return $this->attachInventoryCostUnit(
            $this->db->table('inventory_usage iu')
                ->select('iu.*, t.treatment_id AS treatment_number, t.treatment_name, t.examination_id')
                ->join('treatments t', 't.id = iu.treatment_id AND t.clinic_id = iu.clinic_id', 'left')
        )
            ->where('iu.clinic_id', $clinicId)
            ->where('iu.treatment_id', $treatmentId)
            ->orderBy('iu.usage_date', 'DESC')
            ->orderBy('iu.id', 'DESC')
            ->get()
            ->getResultArray();
    }

    private function inventoryUsageRowsForTreatments(int $clinicId, array $treatmentIds): array
    {
        if ($treatmentIds === []) {
            return [];
        }

        return $this->attachInventoryCostUnit(
            $this->db->table('inventory_usage iu')
                ->select('iu.*, t.treatment_id AS treatment_number, t.treatment_name, t.examination_id')
                ->join('treatments t', 't.id = iu.treatment_id AND t.clinic_id = iu.clinic_id', 'inner')
        )
            ->where('iu.clinic_id', $clinicId)
            ->whereIn('iu.treatment_id', $treatmentIds)
            ->orderBy('iu.usage_date', 'DESC')
            ->orderBy('iu.id', 'DESC')
            ->get()
            ->getResultArray();
    }

    /** Reuse the single shared COGS provenance helper from InventoryUsageModel. */
    private function attachInventoryCostUnit($builder)
    {
        return \App\Models\InventoryUsageModel::attachCostUnit(
            $builder,
            $this->db->escapeIdentifiers($this->db->prefixTable('finances')),
            $this->db->fieldExists('deleted_at', 'finances')
        );
    }

    private function buildTrail(array $chargeLineRows, array $financeRows, array $paymentRows, array $payoutRows, array $inventoryUsageRows, string $context): array
    {
        $summary = [
            'captured_charges' => 0.0,
            'open_charge_lines' => 0,
            'open_charge_amount' => 0.0,
            'charged' => 0.0,
            'paid' => 0.0,
            'refunded' => 0.0,
            'balance_due' => 0.0,
            'provider_share' => 0.0,
            'provider_paid' => 0.0,
            'provider_remaining' => 0.0,
            'inventory_cost' => 0.0,
        ];

        $captured = $open = [];
        foreach ($chargeLineRows as $row) {
            $status = strtolower((string) ($row['status'] ?? 'planned'));
            if ($status !== 'voided') {
                $captured[] = $row;
            }
            if (\App\Models\ClinicalChargeLineModel::isOpen($row)) {
                $summary['open_charge_lines']++;
                $open[] = $row;
            }
        }

        foreach (['captured_charges' => $captured, 'open_charge_amount' => $open] as $key => $charges) {
            $total = FinanceDocumentSummary::nativeTotals($charges);
            $summary[$key] = $total['amount'];
            $summary[$key . '_display'] = $total['display'];
        }

        // Display current receivables and credits without altering original charge
        // values, payment history, or provider obligations.
        if ($financeRows !== []) {
            $clinicId = (int) ($financeRows[0]['clinic_id'] ?? 0);
            $model = new \App\Models\FinanceModel($this->db);
            $financeRows = $model->withInvoiceCorrectionBalances($financeRows, $clinicId);
            if ($clinicId > 0) {
                $children = [];
                foreach ($paymentRows as $payment) {
                    $children[$payment['finance_id']][] = $payment;
                }
                $financeRows = (new StandaloneReceiptProjection($this->db))->withBalances($financeRows, $clinicId, $children);
            }
        }
        $summary['credited'] = 0.0;
        $summary['patient_credit'] = 0.0;
        $summary['credit_applied_in'] = 0.0;
        $summary['credit_applied_out'] = 0.0;

        $invoiceUnits = $directReceipts = [];
        foreach ($financeRows as $row) {
            if (strtolower((string) ($row['transaction_type'] ?? '')) === 'invoice' && (int) ($row['id'] ?? 0) > 0) {
                $invoiceUnits[(int) $row['id']] = ProviderCurrencySummary::currency($row['booked_currency'] ?? null);
            } elseif (($row['transaction_type'] ?? '') === 'payment' && isset($row['id'])) {
                $directReceipts[(int) $row['id']] = true;
            }
        }
        $mismatchedFinanceIds = [];
        $unverifiedPaymentFinanceIds = [];
        $cashEntries = [];
        $adjustmentEntries = [];
        $paidEntries = [];
        $refundedEntries = [];
        foreach ($paymentRows as &$row) {
            $type = strtolower(trim((string) ($row['type'] ?? '')));
            $rawAmount = $row['amount'] ?? null;
            $validAmount = is_numeric($rawAmount) && is_finite((float) $rawAmount) ? max(0, (float) $rawAmount) : null;
            $unit = ProviderCurrencySummary::currency($row['booked_unit'] ?? null);
            $financeId = (int) ($row['finance_id'] ?? 0);
            $tenderUnit = ProviderCurrencySummary::currency($row['currency'] ?? null);
            $fxUnverified = false;
            if ($tenderUnit !== 'UNKNOWN' && $unit !== 'UNKNOWN' && $tenderUnit !== $unit) {
                $origAmt = is_numeric($row['amount_original'] ?? null) && is_finite((float) $row['amount_original']) ? (float) $row['amount_original'] : null;
                $fxRate = is_numeric($row['exchange_rate'] ?? null) && is_finite((float) $row['exchange_rate']) ? (float) $row['exchange_rate'] : null;
                if ($origAmt === null || $origAmt <= 0 || $fxRate === null || $fxRate <= 0 || $validAmount === null
                    || !FinanceSettlementService::withinRoundingTolerance($origAmt, $fxRate, $validAmount)) {
                    $fxUnverified = true;
                    $row['fx_unverified'] = true;
                    if ($financeId > 0) {
                        $mismatchedFinanceIds[$financeId] = $financeId;
                    }
                }
            }
            if ($financeId > 0 && isset($invoiceUnits[$financeId])) {
                if ($unit === 'UNKNOWN' || $invoiceUnits[$financeId] === 'UNKNOWN') {
                    $unverifiedPaymentFinanceIds[$financeId] = $financeId;
                } elseif ($unit !== $invoiceUnits[$financeId]) {
                    $mismatchedFinanceIds[$financeId] = $financeId;
                }
            }
            if ($validAmount === null && $financeId > 0) {
                $unverifiedPaymentFinanceIds[$financeId] = $financeId;
            }
            $entry = [
                'value' => $fxUnverified ? null : $validAmount,
                'unit' => $fxUnverified ? 'UNKNOWN' : $unit,
                'invoice_id' => isset($invoiceUnits[$financeId]) ? $financeId : null,
            ];
            // A direct receipt is itself the collection. Preserve anomalous children as evidence only.
            if (isset($directReceipts[$financeId]) && in_array($type, ['payment', 'adjustment'], true)) {
                continue;
            }
            if ($type === 'payment') {
                $cashEntries[] = $entry;
                $paidEntries[] = $entry;
            } elseif ($type === 'adjustment') {
                $adjustmentEntries[] = $entry;
                $paidEntries[] = $entry;
            } elseif (in_array($type, ['refund', 'void'], true)) {
                $refundedEntries[] = $entry;
            } else {
                // Unknown or blank finance_payments.type must fail closed, never be dropped or guessed.
                if ($financeId > 0) {
                    $unverifiedPaymentFinanceIds[$financeId] = $financeId;
                }
                $paidEntries[] = ['value' => null, 'unit' => $unit, 'invoice_id' => $entry['invoice_id']];
            }
        }
        unset($row);

        $chargedEntries = [];
        $balanceDueEntries = [];
        $appliedEntries = [];
        $unappliedEntries = [];
        $hasAmbiguousReversal = false;
        $creditEntries = ['credited' => [], 'patient_credit' => [], 'credit_applied_in' => [], 'credit_applied_out' => []];
        $hasPositiveInvoiceBalance = false;
        $hasUnverifiedInvoiceBalance = false;
        $hasUnverifiedInvoiceTotal = false;
        $hasPositiveInvoiceTotal = false;
        foreach ($financeRows as $row) {
            $type = strtolower(trim((string) ($row['transaction_type'] ?? '')));
            $unit = ProviderCurrencySummary::currency($row['booked_currency'] ?? null);
            $amount = $this->financeTotal($row);
            if ($type === 'invoice') {
                $fid = (int) ($row['id'] ?? 0);
                $chargedEntries[] = ['value' => $amount, 'unit' => $unit];
                if ($amount === null) {
                    $hasUnverifiedInvoiceTotal = true;
                } elseif ($amount > 0.009) {
                    $hasPositiveInvoiceTotal = true;
                }
                $pos = $row['correction_position'] ?? [];
                foreach ([
                    'credited' => 'credited_base',
                    'patient_credit' => 'patient_credit_base',
                    'credit_applied_in' => 'incoming_base',
                    'credit_applied_out' => 'outgoing_base',
                ] as $bucket => $posKey) {
                    $val = (float) ($pos[$posKey] ?? 0);
                    if ($val != 0.0) {
                        $creditEntries[$bucket][] = ['value' => $val, 'unit' => $unit];
                    }
                }
                if (($row['payment_status'] ?? '') !== 'cancelled') {
                    $rawDue = $row['balance_due'] ?? null;
                    $numericDue = is_numeric($rawDue) && is_finite((float) $rawDue) ? max(0, (float) $rawDue) : null;
                    if ($numericDue !== null && $numericDue > 0.009) {
                        $hasPositiveInvoiceBalance = true;
                    }
                    if ($numericDue === null || isset($mismatchedFinanceIds[$fid])) {
                        $hasUnverifiedInvoiceBalance = true;
                    }
                    $due = isset($mismatchedFinanceIds[$fid]) || isset($unverifiedPaymentFinanceIds[$fid]) ? null : $numericDue;
                    $balanceDueEntries[] = ['value' => $due, 'unit' => $unit];
                }
            } elseif ($type === 'payment') {
                // An unlinked receipt has no proven allocation. Use only the existing linked projection.
                $receipt = $row['standalone_receipt'] ?? null;
                $ambiguous = !empty($row['standalone_receipt_ambiguous']);
                if ($receipt !== null || $ambiguous) {
                    $status = StandaloneReceiptProjection::status($row, $unit);
                    $hasAmbiguousReversal = $hasAmbiguousReversal || $status['unknown'];
                    $verified = !$status['unknown'] && $unit !== 'UNKNOWN'
                        && isset($receipt['allocated_base'], $receipt['available_base'])
                        && InvoiceCorrectionMoney::cents($receipt['allocated_base']) + InvoiceCorrectionMoney::cents($receipt['available_base'])
                            === InvoiceCorrectionMoney::cents($status['net_base']);
                    $appliedEntries[] = ['value' => $verified ? $receipt['allocated_base'] : null, 'unit' => $unit];
                    $unappliedEntries[] = ['value' => $verified ? $receipt['available_base'] : null, 'unit' => $unit];
                }
                $entry = ['value' => $amount, 'unit' => $unit];
                $cashEntries[] = $entry;
                $paidEntries[] = $entry;
            } elseif ($type === 'adjustment') {
                $entry = ['value' => $amount, 'unit' => $unit];
                $adjustmentEntries[] = $entry;
                $paidEntries[] = $entry;
            } elseif ($type === 'refund') {
                $refundedEntries[] = ['value' => $amount, 'unit' => $unit];
            }
        }

        $inventoryEntries = [];
        foreach ($inventoryUsageRows as $row) {
            $rawCost = $row['total_cost'] ?? null;
            $inventoryEntries[] = [
                'value' => is_numeric($rawCost) && is_finite((float) $rawCost) ? max(0, (float) $rawCost) : null,
                'unit' => ProviderCurrencySummary::currency($row['cost_unit'] ?? null),
            ];
        }

        $netSettledEntries = $paidEntries;
        foreach ($refundedEntries as $reversal) {
            $reversal['value'] = $reversal['value'] === null ? null : -$reversal['value'];
            $netSettledEntries[] = $reversal;
        }

        // Reuse the signed ledger entries. Refunds on standalone receipts do not reverse invoice payments.
        $directEntries = [];
        if ($appliedEntries || $creditEntries['credit_applied_in']) {
            foreach ($netSettledEntries as $entry) {
                if (!isset($entry['invoice_id'])) {
                    continue;
                }
                if (isset($mismatchedFinanceIds[$entry['invoice_id']]) || isset($unverifiedPaymentFinanceIds[$entry['invoice_id']])) {
                    $entry['value'] = null;
                }
                $directEntries[] = $entry;
            }
        }
        $hasCurrencyMismatch = $mismatchedFinanceIds !== [];
        foreach ([
            'charged' => $chargedEntries,
            'cash_received' => $cashEntries,
            'direct_settlement' => $directEntries,
            'receipt_applied' => $appliedEntries,
            'receipt_unapplied' => $unappliedEntries,
            'noncash_adjustments' => $adjustmentEntries,
            'gross_settled' => $paidEntries,
            'paid' => $paidEntries,
            'refunded' => $refundedEntries,
            'net_settled' => $netSettledEntries,
            'balance_due' => $balanceDueEntries,
            'credited' => $creditEntries['credited'],
            'patient_credit' => $creditEntries['patient_credit'],
            'credit_applied_in' => $creditEntries['credit_applied_in'],
            'credit_applied_out' => $creditEntries['credit_applied_out'],
            'inventory_cost' => $inventoryEntries,
        ] as $key => $entries) {
            $total = FinanceDocumentSummary::nativeTotals($entries, 'value', 'unit');
            $summary[$key] = $total['amount'];
            $summary[$key . '_display'] = $total['display'];
            if ($entries !== [] && $total['amount'] === null) {
                if ($this->singleKnownUnit($entries) === null) {
                    $hasCurrencyMismatch = true;
                }
                // A missing amount does not by itself establish conflicting units.
                $unknownHistory = in_array($key, ['receipt_applied', 'receipt_unapplied'], true)
                    || ($unverifiedPaymentFinanceIds && !in_array($key, ['charged', 'inventory_cost'], true))
                    || ($key === 'balance_due' && !$mismatchedFinanceIds);
                if ($unknownHistory && in_array(null, array_column($entries, 'value'), true)) {
                    $summary[$key . '_display'] = lang('Finance.historicalBalanceUnavailable');
                }
            }
        }

        // Preserve the recorded events and independent currency checks. Only reconciled reversals establish net receipts.
        if ($hasAmbiguousReversal) {
            $summary['refunded'] = $summary['net_settled'] = null;
            $summary['refunded_display'] = $summary['net_settled_display'] = lang('Finance.historicalBalanceUnavailable');
        }

        $chargedUnit = $chargedEntries ? $this->singleKnownUnit($chargedEntries) : null;
        $creditedUnit = $creditEntries['credited'] ? $this->singleKnownUnit($creditEntries['credited']) : null;
        if ($summary['charged'] === null || $summary['credited'] === null
            || ($chargedEntries && $chargedUnit === null)
            || ($creditEntries['credited'] && $creditedUnit === null)
            || ($chargedUnit !== null && $creditedUnit !== null && $chargedUnit !== $creditedUnit)) {
            $summary['net_charged'] = null;
            $summary['net_charged_display'] = lang('Finance.providerCurrencyUnavailable');
        } else {
            $net = round((float) $summary['charged'] - (float) $summary['credited'], 2);
            $netUnit = $chargedUnit ?? $creditedUnit;
            $summary['net_charged'] = $net;
            $summary['net_charged_display'] = $netUnit !== null ? ProviderCurrencySummary::native($net, $netUnit) : '—';
        }
        $summary['currency_mismatch'] = $hasCurrencyMismatch;
        $summary['mismatched_finance_ids'] = array_values($mismatchedFinanceIds);
        $summary['unverified_finance_ids'] = array_values(array_unique(array_merge(
            array_values($mismatchedFinanceIds),
            array_values($unverifiedPaymentFinanceIds)
        )));
        $summary['has_positive_invoice_balance'] = $hasPositiveInvoiceBalance;
        $summary['has_unverified_invoice_balance'] = $hasUnverifiedInvoiceBalance || $unverifiedPaymentFinanceIds !== [];
        $summary['has_unverified_invoice_total'] = $hasUnverifiedInvoiceTotal;
        $summary['has_positive_invoice_total'] = $hasPositiveInvoiceTotal;
        $summary['invoice_currency_mismatch'] = $mismatchedFinanceIds !== [] || $hasUnverifiedInvoiceBalance || $hasUnverifiedInvoiceTotal;

        $providerSummary = ProviderCurrencySummary::summarize($payoutRows);
        foreach (['provider_share', 'provider_paid', 'provider_remaining'] as $key) { $summary[$key] = $providerSummary[$key]; }
        $summary['provider_currency_summary'] = $providerSummary;

        return [
            'context' => $context,
            'summary' => $summary,
            'charge_lines' => $chargeLineRows,
            'finance_rows' => $financeRows,
            'payment_rows' => $paymentRows,
            'provider_payouts' => $payoutRows,
            'inventory_usage_rows' => $inventoryUsageRows,
            'has_records' => $chargeLineRows !== [] || $financeRows !== [] || $paymentRows !== [] || $payoutRows !== [] || $inventoryUsageRows !== [],
        ];
    }

    private function ids(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    private function uniqueRowsById(array $rows): array
    {
        $unique = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $unique[$id] = $row;
        }

        return array_values($unique);
    }

    private function singleKnownUnit(array $entries): ?string
    {
        $units = [];
        foreach ($entries as $entry) {
            $unit = ProviderCurrencySummary::currency($entry['unit'] ?? null);
            if ($unit === 'UNKNOWN') {
                return null;
            }
            $units[$unit] = true;
        }
        return count($units) === 1 ? (string) array_key_first($units) : null;
    }

    private function financeTotal(array $row): ?float
    {
        if (array_key_exists('total_amount', $row) && $row['total_amount'] !== null && $row['total_amount'] !== '') {
            return is_numeric($row['total_amount']) && is_finite((float) $row['total_amount'])
                ? max(0, (float) $row['total_amount'])
                : null;
        }
        if (!array_key_exists('amount', $row) || $row['amount'] === null || $row['amount'] === ''
            || !is_numeric($row['amount']) || !is_finite((float) $row['amount'])) {
            return null;
        }
        $discount = $row['discount_amount'] ?? 0;
        $tax = $row['tax_amount'] ?? 0;
        if (!is_numeric($discount) || !is_finite((float) $discount) || !is_numeric($tax) || !is_finite((float) $tax)) {
            return null;
        }

        return max(0, (float) $row['amount'] - (float) $discount + (float) $tax);
    }
}
