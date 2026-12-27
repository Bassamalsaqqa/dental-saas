<?php

namespace App\Services;

use App\Models\ClinicalChargeLineModel;

class ClinicalChargeLineService
{
    public const CURRENCIES = ['ILS', 'USD', 'JOD', 'EUR', 'GBP'];

    private ClinicalChargeLineModel $chargeLineModel;

    public function __construct(?ClinicalChargeLineModel $chargeLineModel = null)
    {
        $this->chargeLineModel = $chargeLineModel ?? new ClinicalChargeLineModel();
    }

    public function getActiveForTreatment(int $clinicId, int $treatmentId): ?array
    {
        return $this->treatmentChargeState($clinicId, $treatmentId)['charge_line'];
    }

    public function treatmentChargeState(int $clinicId, int $treatmentId): array
    {
        $rows = $this->chargeLineModel
            ->where('clinic_id', $clinicId)
            ->where('treatment_id', $treatmentId)
            ->orderBy('id', 'DESC')
            ->findAll();

        return self::historyState($rows);
    }

    // Newest first. A void can retire a display row without retiring its finance link.
    private static function historyState(array $rows): array
    {
        $active = null;
        $protected = false;
        foreach ($rows as $row) {
            if ($row['status'] !== 'voided' && ($row['source_entity_type'] ?? 'treatment') === 'treatment') {
                $protected = $protected || $active !== null;
                $active ??= $row;
            }
            if ($row['finance_id'] !== null || $row['status'] === 'invoiced') {
                $protected = true;
            }
        }
        return ['charge_line' => $active, 'charge_protected' => $protected];
    }

    /** Multiple live source charges or previous billing need reconciliation before quoting or billing. */
    private function unclaimedCharges(int $clinic, int $patient, bool $lock = false)
    {
        return $this->chargeLineModel->db->table('clinical_charge_lines c')
            ->join($this->chargeLineModel->db->prefixTable('clinical_charge_lines') . ' prior', ClinicalChargeLineModel::conflictCondition('c'), 'left', false)
            ->where(['c.clinic_id'=>$clinic, 'c.patient_id'=>$patient, 'c.finance_id'=>null, 'prior.id'=>null])
            ->where('NOT ' . ExaminationError::chargePredicate($this->chargeLineModel->db, 'c', $lock), null, false)
            ->where('c.net_production_amount >', 0);
    }

    /** A quotation includes only priced, unfinished work, never receipts or account balances. */
    public function plannedCharges(int $clinic, int $patient): array
    {
        return $this->unclaimedCharges($clinic, $patient)
            ->select('t.treatment_name, t.treatment_type, t.tooth_number, c.quantity, c.net_production_amount, c.currency')
            ->join('treatments t', 't.id=c.treatment_id AND t.id=c.source_entity_id AND t.clinic_id=c.clinic_id AND t.patient_id=c.patient_id')
            ->where(['c.source_entity_type'=>'treatment', 't.deleted_at'=>null])
            ->whereIn('t.status', ['active','on_hold'])->whereIn('c.status', ['planned','accepted'])
            ->orderBy('c.id')->get()->getResultArray();
    }

    public function getInvoiceableForPatient(int $clinicId, int $patientId): array
    {
        return $this->invoiceable($clinicId, $patientId);
    }

    private function invoiceable(int $clinic, int $patient, array $ids = [], bool $lock = false): array
    {
        $db = $this->chargeLineModel->db;
        $query = $this->unclaimedCharges($clinic, $patient, $lock)->select('c.*, t.status AS treatment_status')
            ->join('treatments t', 't.id=c.treatment_id AND t.clinic_id=c.clinic_id AND t.patient_id=c.patient_id', 'left')
            ->where('t.deleted_at', null)
            ->where('c.status', 'completed');
        // Late charges and charges present at completion use the same evidence.
        // The locked claim compares these terms with the quote before creating any payout.
        if ($db->tableExists('treatment_earning_terms') && $db->fieldExists('treating_user_id', 'treatments')) {
            $query->select('terms.provider_user_id AS completed_by_provider, terms.earning_basis AS completion_basis')
                ->join($db->prefixTable('treatment_earning_terms') . ' terms',
                    "terms.clinic_id=t.clinic_id AND terms.treatment_id=t.id AND terms.patient_id=t.patient_id
                    AND terms.provider_user_id=t.treating_user_id AND terms.completed_at=t.completion_date
                    AND DATE(terms.completed_at)=t.end_date AND c.source_entity_type='treatment'
                    AND (c.provider_type='none' OR (c.provider_type='user' AND c.provider_user_id=terms.provider_user_id))",
                    'left', false);
        }
        if ($ids) {
            $query->whereIn('c.id', $ids);
        } else {
            $query->orderBy('c.service_date');
        }
        $sql = $query->orderBy('c.id')->getCompiledSelect();
        try {
            $result = $db->query($sql . ($lock ? ' FOR UPDATE NOWAIT' : ''));
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException $failure) {
            $result = false;
        }
        if (!$result) {
            $code = (int) ($db->error()['code'] ?: ($failure ?? null)?->getCode());
            if ($lock && in_array($code, [1020, 1205, 1213, 3572], true)) {
                return [];
            }
            throw new \RuntimeException('Cannot verify invoiceable charges.', $code, $failure ?? null);
        }
        return array_values(array_filter($result->getResultArray(), ClinicalChargeLineModel::isInvoiceable(...)));
    }

    public function getRowsForFinance(int $clinicId, int $financeId): array
    {
        return (new MoneyTrailService($this->chargeLineModel->db))->invoiceLines($clinicId, $financeId);
    }

    public static function selectionIds(mixed $raw): ?array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            return null;
        }
        $ids = [];
        foreach ($raw as $value) {
            $id = ClinicSchedulingSettings::positiveInt($value);
            if ($id === null) {
                return null;
            }
            $ids[] = $id;
        }
        return array_values(array_unique($ids));
    }

    public static function invoiceCurrency(array $rows): ?string
    {
        $currency = null;
        foreach ($rows as $row) {
            $unit = $row['currency'] ?? null;
            if (!empty($row['entered_in_error']) || !in_array($unit, self::CURRENCIES, true) || ($currency !== null && $unit !== $currency)) {
                return null;
            }
            $currency = $unit;
        }
        return $currency;
    }

    /** Invoice amounts exclude negative contributions. History retains signed values. */
    public static function invoiceQuote(array $rows, mixed $prices = []): ?array
    {
        $currency = self::invoiceCurrency($rows);
        if ($currency === null) {
            return null;
        }
        if (!is_array($prices) || ($prices && count($prices) !== count($rows))) return null;
        $cents = 0;
        $changes = [];
        try {
            foreach ($rows as $row) {
                $amount = max(0, InvoiceCorrectionMoney::cents($row['net_production_amount'] ?? 0));
                if ($prices) {
                    $id = (int)$row['id'];
                    $price = $prices[$id] ?? null;
                    if (!array_key_exists('invoice_price', $row) || $row['invoice_price'] !== null
                        || !is_array($price) || !FinanceWebMoney::valid($price['amount'] ?? null)
                        || ($price['original'] ?? null) !== InvoiceCorrectionMoney::decimal($amount)) return null;
                    $amount = InvoiceCorrectionMoney::nonNegative(str_starts_with((string)$price['amount'], '.') ? '0'.$price['amount'] : $price['amount']);
                    $value = InvoiceCorrectionMoney::decimal($amount);
                    if ($value !== $price['original']) $changes[$id] = ['before'=>$price['original'], 'after'=>$value];
                }
                $cents = InvoiceCorrectionMoney::sum($cents, $amount);
            }
        } catch (\DomainException) {
            return null;
        }
        $total = $cents / 100.0;
        return $cents > 0 ? compact('currency', 'total') + ($changes ? ['changes'=>$changes] : []) : null;
    }

    /** A typo can be repaired in place only if all of the source prices are still current. */
    public static function recoverPrices(array $rows, mixed $prices): array
    {
        if (!is_array($prices) || !$prices || count($prices) !== count($rows)) return [];
        $originals = $draft = [];
        foreach ($prices as $id => $price) {
            if (!is_string($price['amount'] ?? null) || !is_string($price['original'] ?? null)) return [];
            $originals[$id] = ['original'=>$price['original'], 'amount'=>$price['original']];
            $draft[$id] = $price['amount'];
        }
        return self::invoiceQuote($rows, $originals) ? $draft : [];
    }

    public function prepareInvoiceSelection(int $clinicId, int $patientId, array $ids, mixed $prices = []): array
    {
        $ids = self::selectionIds($ids);
        if ($ids === null) {
            return ['success' => false, 'message' => lang('Finance.checkoutInvalid')];
        }
        if ($ids === []) {
            return ['success' => true, 'rows' => [], 'total' => 0.0, 'currency' => null, 'service_details' => '', 'examination_id' => null];
        }

        $rows = $this->invoiceable($clinicId, $patientId, $ids, (int)$this->chargeLineModel->db->transDepth > 0);

        if (count($rows) !== count($ids)) {
            return ['success' => false, 'message' => lang('Finance.chargeSelectionUnavailable')];
        }

        $quote = self::invoiceQuote($rows, $prices);
        if (!$quote) {
            return ['success' => false, 'message' => lang(self::recoverPrices($rows, $prices)
                ? 'Finance.invalidInvoicePrice' : 'Finance.chargeSelectionUnavailable')];
        }
        $currency = $quote['currency'];
        $changes = $quote['changes'] ?? [];
        $details = [];
        $examinationIds = [];
        foreach ($rows as $row) {
            $amount = (float) ($changes[$row['id']]['after'] ?? $row['net_production_amount']);

            $label = (string) ($row['procedure_name'] ?? 'Clinical charge');
            $details[] = $label . ' - ' . number_format($amount, 2) . ' ' . $currency;
            $examinationIds[] = (int) ($row['examination_id'] ?? 0);
        }

        $examinationIds = array_values(array_unique($examinationIds));

        return [
            'success' => true,
            'rows' => $rows,
            'total' => $quote['total'],
            'changes' => $changes,
            'currency' => $currency,
            'service_details' => implode("\n", $details),
            'examination_id' => count($examinationIds) === 1 && $examinationIds[0] ? $examinationIds[0] : null,
        ];
    }

    /** The invoice creator owns the transaction; a stale selection must roll it back. */
    public function markInvoiced(int $clinicId, array $ids, int $financeId, ?array $expectedRows = null, array $changes = []): bool
    {
        $db = $this->chargeLineModel->db;
        if ((int) $db->transDepth !== 1 || $db->transStatus() === false || $clinicId <= 0 || $financeId <= 0) {
            throw new \DomainException('Clinical charge claiming requires one healthy invoice transaction.');
        }
        $ids = self::selectionIds($ids);
        if ($ids === null) { return false; }
        sort($ids, SORT_NUMERIC);
        if ($ids === []) { return true; }
        (new FinanceCreationGuard($db))->lockParents($clinicId);
        $table = static fn (string $name): string => $db->escapeIdentifiers($db->prefixTable($name));
        $invoice = $db->query('SELECT id, clinic_id, patient_id, transaction_type FROM ' . $table('finances')
            . ' WHERE clinic_id = ? AND id = ? FOR UPDATE NOWAIT', [$clinicId, $financeId]);
        if ($invoice === false || !($invoice = $invoice->getRowArray())
            || $invoice['transaction_type'] !== 'invoice' || (int) $invoice['patient_id'] <= 0) {
            return false;
        }
        $rows = $this->invoiceable($clinicId, (int) $invoice['patient_id'], $ids, true);
        if (count($rows) !== count($ids)) { return false; }
        $expectedById = [];
        if ($expectedRows !== null) {
            foreach ($expectedRows as $expected) {
                if (!is_array($expected) || ClinicSchedulingSettings::positiveInt($expected['id'] ?? null) === null || isset($expectedById[(int) $expected['id']])) { return false; }
                $expectedById[(int) $expected['id']] = $expected;
            }
            if (count($expectedById) !== count($ids)) { return false; }
        }
        foreach ($rows as $row) {
            if ($expectedRows !== null) {
                $expected = $expectedById[(int) $row['id']] ?? null;
                if ($expected === null) { return false; }
                unset($row['treatment_status'], $expected['treatment_status']);
                ksort($row); ksort($expected);
                if ($row !== $expected) { return false; }
            }
        }
        if ($changes) {
            // The rows above are locked. Claim and price them in one clinic-scoped statement.
            if (array_diff_key($changes, $expectedById)) return false;
            $updates = [];
            $now = date('Y-m-d H:i:s');
            foreach ($rows as $row) {
                $change = $changes[$row['id']] ?? null;
                if ($row['status'] !== 'completed' || $row['finance_id'] !== null
                    || (array_key_exists($row['id'], $changes) && !FinanceWebMoney::valid($change['after'] ?? null))) return false;
                $updates[] = ['id'=>$row['id'], 'clinic_id'=>$clinicId, 'patient_id'=>$invoice['patient_id'],
                    'finance_id'=>$financeId, 'status'=>'invoiced', 'updated_at'=>$now,
                    'invoice_price'=>$change['after'] ?? null];
            }
            return $db->table('clinical_charge_lines')->updateBatch($updates, ['clinic_id','patient_id','id']) === count($ids);
        }
        return (bool) $db->table('clinical_charge_lines')->where('clinic_id', $clinicId)
            ->where('patient_id', (int) $invoice['patient_id'])->whereIn('id', $ids)
            ->where('status', 'completed')->where('finance_id', null)
            ->update(['finance_id' => $financeId, 'status' => 'invoiced', 'updated_at' => date('Y-m-d H:i:s')])
            && $db->affectedRows() === count($ids);
    }

    public function syncTreatmentChargeLine(int $clinicId, array $treatment, array $payload, ?int $userId = null, ?int $previousPatient = null): array
    {
        $treatmentId = (int) ($treatment['id'] ?? 0);
        if ($treatmentId <= 0 || (int) ($treatment['clinic_id'] ?? 0) !== $clinicId) {
            return ['success' => false, 'message' => 'Invalid treatment context for charge capture.'];
        }

        $db = $this->chargeLineModel->db;
        $previousPatient ??= (int) ($treatment['patient_id'] ?? 0);
        return ClinicalWriteTransaction::run($db, function () use (
            $db, $clinicId, $treatment, $treatmentId, $payload, $userId, $previousPatient
        ) {
            // Standalone captures also need the parent locks held by routed edits.
            ClinicalWriteTransaction::lockParents($db, $clinicId, $treatment['patient_id'], $treatment['examination_id'] ?? null, $previousPatient);
            $table = $db->escapeIdentifiers($db->prefixTable('treatments'));
            $parent = $db->query("SELECT patient_id, examination_id, status FROM $table WHERE clinic_id = ? AND id = ?
                AND deleted_at IS NULL FOR UPDATE NOWAIT", [$clinicId, $treatmentId]);
            if (!$parent) {
                throw new \RuntimeException('Could not lock treatment charge.', (int) $db->error()['code']);
            }
            $row = $parent->getRowArray();
            if (!$row || (int) $row['patient_id'] !== (int) $treatment['patient_id']
                || (int) $row['examination_id'] !== (int) ($treatment['examination_id'] ?? 0)) {
                throw new \DomainException('Invalid treatment context for charge capture.');
            }
            $treatment['status'] = $row['status'];
            return $this->syncLocked($clinicId, $treatmentId, $treatment, $payload, $userId, $previousPatient);
        });
    }

    /** The treatment lock serializes new charges even when there is no current line. */
    public function lockedTreatmentChargeState(int $clinicId, int $treatmentId): array
    {
        $db = $this->chargeLineModel->db;
        if (!$db->transDepth || $clinicId <= 0 || $treatmentId <= 0) {
            throw new \DomainException('A treatment transaction is required.');
        }
        $table = $db->escapeIdentifiers($db->prefixTable('clinical_charge_lines'));
        $query = $db->query("SELECT * FROM $table WHERE clinic_id = ? AND treatment_id = ?
            ORDER BY id DESC FOR UPDATE NOWAIT",
            [$clinicId, $treatmentId]);
        if (!$query) {
            throw new \RuntimeException('Could not lock treatment charge.');
        }
        return self::historyState($query->getResultArray());
    }

    public function completeTreatmentCharge(array $treatment, ?array $procedure): void
    {
        $clinic = (int) $treatment['clinic_id'];
        $id = (int) $treatment['id'];
        if (ExaminationError::blocked($this->chargeLineModel->db, $clinic, (int)($treatment['examination_id'] ?? 0))) {
            throw new ClinicalRecordChanged();
        }
        // Only the initial transition may capture terms, even if a charge is added later.
        (new ProviderEarnings($this->chargeLineModel->db))->captureCompletion($treatment, $procedure);
        $state = $this->lockedTreatmentChargeState($clinic, $id);
        $line = $state['charge_line'];
        if (!$line || $state['charge_protected']) {
            return;
        }
        if (ExaminationError::blocked($this->chargeLineModel->db, $clinic, (int)($line['examination_id'] ?? 0))
            || (int) $line['patient_id'] !== (int) $treatment['patient_id'] || (int) $line['source_entity_id'] !== $id
            || (!empty($procedure['clinical_charge_line_id']) && (int) $procedure['clinical_charge_line_id'] !== (int) $line['id'])) {
            throw new ClinicalRecordChanged();
        }
        if ($line['status'] === 'completed') {
            return;
        }
        $db = $this->chargeLineModel->db;
        if (!$db->table('clinical_charge_lines')->where(['clinic_id'=>$clinic, 'id'=>$line['id'], 'finance_id'=>null])
            ->whereIn('status', ['planned','accepted'])->update(['status'=>'completed', 'updated_at'=>date('Y-m-d H:i:s')])
            || $db->affectedRows() !== 1) {
            throw new ClinicalRecordChanged();
        }
    }

    private function syncLocked(int $clinicId, int $treatmentId, array $treatment, array $payload, ?int $userId, int $previousPatient): array
    {
        $db = $this->chargeLineModel->db;
        $state = $this->lockedTreatmentChargeState($clinicId, $treatmentId);
        $existing = $state['charge_line'];
        $enabled = $this->truthy($payload['charge_enabled'] ?? null);
        if (($enabled || $existing) && (ExaminationError::blocked($db, $clinicId, (int)($treatment['examination_id'] ?? 0))
            || ExaminationError::blocked($db, $clinicId, (int)($existing['examination_id'] ?? 0)))) {
            return $enabled ? ['success' => false, 'message' => lang('ClinicalReview.enteredError')]
                : ['success' => true, 'line' => null];
        }

        if ($state['charge_protected'] || ($existing && !ClinicalChargeLineModel::isOpen($existing))) {
            return $enabled
                ? ['success' => false, 'message' => 'This treatment charge is already invoiced. Use the finance workflow for adjustments.']
                : ['success' => true, 'line' => null];
        }
        $scope = [
            'clinic_id' => $clinicId, 'treatment_id' => $treatmentId, 'source_entity_type' => 'treatment',
            'source_entity_id' => $treatmentId, 'finance_id' => null, 'patient_id' => $previousPatient,
        ];
        if ($existing && ((int) $existing['source_entity_id'] !== $treatmentId
            || (int) $existing['patient_id'] !== $previousPatient || $existing['source_entity_type'] !== 'treatment')) {
            return ['success' => false, 'message' => 'Invalid treatment context for charge capture.'];
        }

        // A form without charge controls must never cancel or reprice a locked row.
        if ($existing && (!array_key_exists('charge_enabled', $payload)
            || !in_array($existing['currency'], self::CURRENCIES, true))) {
            if (!empty($existing['appointment_id'])) {
                (new ClinicalAppointmentContextService($db))->resolve(
                    $clinicId, (int) $treatment['patient_id'], (int) $existing['appointment_id']
                );
            }
            $changes = [
                'patient_id' => (int) $treatment['patient_id'],
                'examination_id' => !empty($treatment['examination_id']) ? (int) $treatment['examination_id'] : null,
                'service_date' => $treatment['start_date'] ?? null,
            ];
            $id = (int) $existing['id'];
            if (!$db->table('clinical_charge_lines')->where($scope + ['id' => $id, 'status' => $existing['status']])
                ->update($changes) || !($line = $this->verifiedLine($clinicId, $id, $changes + array_diff_key($existing, ['updated_at' => true])))) {
                throw new \RuntimeException('Could not verify preserved treatment charge.');
            }
            return ['success' => true, 'line' => $line];
        }

        if (!$enabled && array_key_exists('charge_enabled', $payload) && !in_array($payload['charge_enabled'], [0, '0', false], true)) {
            return ['success' => false, 'message' => lang('Finance.checkoutInvalid')];
        }
        if ($enabled && !in_array($payload['charge_currency'] ?? null, self::CURRENCIES, true)) {
            return ['success' => false, 'message' => lang('Finance.checkoutInvalid')];
        }

        if (!$enabled) {
            if ($existing) {
                $void = [
                    'status' => 'voided',
                    'voided_by' => $userId,
                    'voided_at' => date('Y-m-d H:i:s'),
                ];
                $id = (int) $existing['id'];
                // The model's full-line normalizer would reset price and provider on a partial void.
                if (!$db->table('clinical_charge_lines')->where($scope + [
                    'id' => $id, 'status' => $existing['status'],
                ])->update($void + ['updated_at' => $void['voided_at']]) || $db->affectedRows() !== 1
                    || !$this->verifiedLine($clinicId, $id, $void + $scope)) {
                    throw new \RuntimeException('Could not verify charge cancellation.');
                }
            }

            return ['success' => true, 'line' => null];
        }

        $providerType = (string) ($payload['charge_provider_type'] ?? 'none');
        if (!in_array($providerType, ['none', 'user', 'guest'], true)) {
            $providerType = 'none';
        }

        $providerUserId = null;
        $providerSnapshot = trim((string) ($payload['charge_provider_name_snapshot'] ?? ''));
        if ($providerType === 'user') {
            $providerUserId = ClinicSchedulingSettings::positiveInt($payload['charge_provider_user_id'] ?? null);
            if (!$providerUserId || !(new \App\Models\ClinicUserModel($db))->findActiveMembershipByClinicAndUser($clinicId, $providerUserId)) {
                return ['success' => false, 'message' => lang('DoctorScheduleSettings.invalidDoctor')];
            }
            $providerSnapshot = null;
        } elseif ($providerType === 'guest' && $providerSnapshot === '') {
            return ['success' => false, 'message' => 'Outside provider name is required when outside provider is selected.'];
        } elseif ($providerType === 'none') {
            $providerSnapshot = null;
        }

        $status = ($treatment['status'] ?? '') === 'completed' ? 'completed'
            : (($payload['charge_status'] ?? '') === 'accepted' ? 'accepted' : 'planned');

        $appointmentId = array_key_exists('appointment_id', $payload)
            ? (!empty($payload['appointment_id']) ? (int) $payload['appointment_id'] : null)
            : (!empty($existing['appointment_id']) ? (int) $existing['appointment_id'] : null);
        try {
            (new ClinicalAppointmentContextService($db))->resolve(
                $clinicId,
                (int) ($treatment['patient_id'] ?? 0),
                $appointmentId
            );
        } catch (\DomainException $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }

        // Do not mix amended clinical data into a captured charge on a later materials edit.
        $captured = ($treatment['status'] ?? null) === 'completed' ? $existing : null;
        $data = [
            'clinic_id' => $clinicId,
            'patient_id' => (int) ($treatment['patient_id'] ?? 0),
            'appointment_id' => $appointmentId,
            'examination_id' => !empty($treatment['examination_id']) ? (int) $treatment['examination_id'] : null,
            'treatment_id' => $treatmentId,
            'source_entity_type' => 'treatment',
            'source_entity_id' => $treatmentId,
            'provider_type' => $providerType,
            'provider_user_id' => $providerUserId,
            'provider_name_snapshot' => $providerSnapshot,
            'procedure_name' => trim((string) ($payload['charge_procedure_name'] ?? '')) ?: (string) ($captured['procedure_name'] ?? $treatment['treatment_name'] ?? 'Treatment charge'),
            'tooth_numbers' => $captured ? $captured['tooth_numbers'] : ($treatment['tooth_number'] ?? null),
            'quantity' => $this->decimal($payload['charge_quantity'] ?? $existing['quantity'] ?? 1, 1),
            'unit_price' => $this->decimal($payload['charge_unit_price'] ?? $existing['unit_price'] ?? 0, 0),
            'discount_amount' => $this->decimal($payload['charge_discount_amount'] ?? $existing['discount_amount'] ?? 0, 0),
            'tax_amount' => $this->decimal($payload['charge_tax_amount'] ?? $existing['tax_amount'] ?? 0, 0),
            'currency' => $payload['charge_currency'],
            'service_date' => !empty($treatment['start_date']) ? (string) $treatment['start_date'] : null,
            'charge_date' => $existing ? $existing['charge_date'] : date('Y-m-d'),
            'status' => $status,
            'notes' => trim((string) ($payload['charge_notes'] ?? '')) ?: null,
            'created_by' => $existing ? $existing['created_by'] : $userId,
        ];

        if ($existing) {
            $lineId = (int) $existing['id'];
            $inputs = array_intersect_key($data, array_flip(['quantity', 'unit_price', 'discount_amount', 'tax_amount']));
            $repriced = array_diff_assoc($inputs, $existing) !== [];
            $data['adjustment_amount'] = $existing['adjustment_amount'];
            // A currency label change alone does not authorize conversion or historical repair.
            $data += $repriced ? ClinicalChargeLineModel::pricing($data) : [
                'gross_amount' => $existing['gross_amount'],
                'net_production_amount' => $existing['net_production_amount'],
            ];
            $changes = array_filter($data, static fn ($value, $key) =>
                $value === null || $existing[$key] === null
                    ? $value !== $existing[$key]
                    : (string) $value !== (string) $existing[$key], ARRAY_FILTER_USE_BOTH);
            $ok = $this->chargeLineModel->validate($data) && (!$changes ||
                $db->table('clinical_charge_lines')->where($scope + [
                    'id' => $lineId, 'status' => $existing['status'],
                ])->update($changes + ['updated_at' => date('Y-m-d H:i:s')]));
        } else {
            $data += ClinicalChargeLineModel::pricing($data);
            $ok = (bool) $this->chargeLineModel->insert($data);
            $lineId = (int) $this->chargeLineModel->getInsertID();
        }

        if (!$ok) {
            $errors = $this->chargeLineModel->errors();
            return [
                'success' => false,
                'message' => $errors ? implode(' ', array_values($errors)) : 'Failed to save treatment charge line.',
            ];
        }

        $line = $this->verifiedLine($clinicId, $lineId, $data + $scope);
        if (!$line) {
            throw new \RuntimeException('Could not verify treatment charge.');
        }
        return ['success' => true, 'line' => $line];
    }

    private function verifiedLine(int $clinicId, int $id, array $expected): ?array
    {
        $db = $this->chargeLineModel->db;
        $table = $db->escapeIdentifiers($db->prefixTable('clinical_charge_lines'));
        $query = $db->query("SELECT * FROM $table WHERE clinic_id = ? AND id = ? FOR UPDATE NOWAIT", [$clinicId, $id]);
        $line = $query ? $query->getRowArray() : null;
        foreach ($expected + ['id' => $id] as $field => $value) {
            if (!$line || !array_key_exists($field, $line)
                || ($value === null ? $line[$field] !== null : (string) $line[$field] !== (string) $value)) {
                return null;
            }
        }
        return $line;
    }

    private function truthy($value): bool
    {
        return in_array($value, [1, '1', true, 'true', 'on', 'yes'], true);
    }

    private function decimal($value, float $fallback): string
    {
        if ($value === null || $value === '') {
            return number_format($fallback, 2, '.', '');
        }

        return number_format(max(0, (float) $value), 2, '.', '');
    }
}
