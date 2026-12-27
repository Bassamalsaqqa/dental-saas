<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use Config\Database;

/** Append-only operational corrections. Preserve issued terms, clinical records and completed payments. */
class InvoiceCorrectionService
{
    private BaseConnection $db;
    /** Test clock seam only; no request input can set it. */
    public $clock = null;
    private function instant(): \DateTimeImmutable
    {
        $instant = $this->clock ? ($this->clock)() : new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        if (!$instant instanceof \DateTimeImmutable) { throw new \RuntimeException('Invalid operational correction clock.'); }
        return $instant;
    }
    private function businessNow(int $clinic): \DateTimeImmutable
    {
        return $this->instant()->setTimezone((new ClinicSchedulingSettings($this->db))->timezone($clinic));
    }

    public function __construct(?BaseConnection $db = null) { $this->db = $db ?? Database::connect(); }
    private function table(string $table): string { return $this->db->escapeIdentifiers($this->db->prefixTable($table)); }
    private function rows(string $table, array $where, bool $locked = false, ?string $asOf = null, string $date = 'created_at'): array
    {
        $builder = $this->db->table($table);
        foreach ($where as $key => $value) {
            if (is_array($value)) {
                if (!$value) return [];
                $builder->whereIn($key, $value)->orderBy($key);
            } else {
                $builder->where($key, $value);
            }
        }
        if ($asOf !== null) $builder->where($date . ' <=', $asOf);
        $sql = $builder->orderBy('id')->getCompiledSelect();
        $query = $this->db->query($sql . ($locked ? ' FOR UPDATE NOWAIT' : ''));
        if ($query === false) { throw new \RuntimeException('Financial state is busy or unavailable; roll back and retry.'); }
        return $query->getResultArray();
    }
    private function invoice(int $clinic, int $id, bool $locked = false): array
    {
        if ($clinic <= 0 || $id <= 0) { throw new \DomainException('Invalid invoice context.'); }
        $row = $this->rows('finances', ['clinic_id' => $clinic, 'id' => $id], $locked)[0] ?? null;
        if (!$row || ($row['transaction_type'] ?? '') !== 'invoice' || (int) ($row['patient_id'] ?? 0) <= 0) {
            throw new \DomainException('Invoice is not available in this clinic.');
        }
        return $row;
    }
    /** Tenant-scoped visibility checks; callers decide web/API concealment semantics. */
    public function assertInvoiceAvailable(int $clinic, int $invoice): void
    {
        $this->invoice($clinic, $invoice);
    }
    public function documentInvoiceId(int $clinic, int $correction): int
    {
        return (int) $this->correction($clinic, $correction)['finance_id'];
    }

    private function correction(int $clinic, int $correction): array
    {
        $row = $this->supportsSchema() ? ($this->rows('invoice_corrections', ['clinic_id' => $clinic, 'id' => $correction])[0] ?? null) : null;
        if (!$row) { throw new \DomainException('Correction document not available.'); }
        return $row;
    }
    private const LEDGER_TABLES = [
        'invoice_corrections', 'invoice_correction_lines', 'invoice_credit_applications',
        'invoice_correction_approvals', 'invoice_correction_sequences', 'invoice_replacement_links',
        'invoice_credit_application_reversals',
    ];

    /** A partly installed or unreadable ledger cannot prove an invoice has no corrections. */
    public function schemaAbsent(): bool
    {
        if (!$this->db->tableExists('finances')) return false;
        foreach (self::LEDGER_TABLES as $table) {
            if ($this->db->tableExists($table)) return false;
        }
        return true;
    }

    public function supportsSchema(): bool
    {
        foreach (self::LEDGER_TABLES as $table) {
            if (!$this->db->tableExists($table)) { return false; }
        }
        return true;
    }
    public function hasEffects(int $clinic, int $invoice, bool $locked = false): bool
    {
        if (ReceiptAllocation::history($this->db, $clinic, $invoice, $locked)) return true;
        if (!$this->supportsSchema()) { return false; }
        foreach ([['invoice_corrections','finance_id'],['invoice_credit_applications','source_finance_id'],['invoice_credit_applications','target_finance_id']] as [$table,$column]) {
            $q = $this->db->query('SELECT id FROM ' . $this->table($table) . ' WHERE clinic_id = ? AND ' . $this->db->escapeIdentifiers($column) . ' = ? LIMIT 1' . ($locked ? ' FOR UPDATE NOWAIT' : ''), [$clinic, $invoice]);
            if ($q === false) { throw new \RuntimeException('Correction history is busy or unavailable.'); }
            if ($q->getRowArray() !== null) { return true; }
        }
        return false;
    }
    public function assertEnabled(): void
    {
        $config = config('InvoiceCorrections');
        if (!$config || $config->enabled !== true || $config->documentMode !== 'operational' || !$this->supportsSchema()) {
            throw new \DomainException('Operational invoice corrections are not enabled.');
        }
    }
    private function authorize(int $clinic, int $actor, string $action): void
    {
        $permissions = new PermissionService($this->db);
        $contextActor = \App\Libraries\ApiRuntimeContext::getUserId();
        $apiClinic = \App\Libraries\ApiRuntimeContext::getClinicId();
        if (($contextActor === null) !== ($apiClinic === null) || ($apiClinic !== null && $apiClinic !== $clinic)) {
            throw new \DomainException('Invalid financial context.');
        }
        if ($contextActor === null) { $contextActor = session()->get('user_id'); }
        if ($actor <= 0 || (int) $contextActor !== $actor || $permissions->resolveCurrentClinicId() !== $clinic) { throw new \DomainException('Invalid authorized financial context.'); }
        if (\App\Libraries\ApiRuntimeContext::getUserId() === null) {
            if (!$permissions->allowsClinicWork($actor, $clinic)) throw new \DomainException('Invalid clinic visit.');
            if (session('is_impersonating') === true) return;
        }
        $this->assertCurrentRolePermission($clinic, $actor, $action);
    }
    private function assertCurrentRolePermission(int $clinic, int $actor, string $action): void
    {
        $access = new PermissionService($this->db);
        $grants = $access->tenantGrants($actor, $clinic, $this->db->transDepth > 0, true);
        if (!$access->granted($grants, 'finance', $action)) {
            throw new \DomainException('Current clinic permission is unavailable or financial authority changed.');
        }
    }

    private function begin(): void
    {
        if ((int) $this->db->transDepth !== 0 || !$this->db->transStatus() || !$this->db->transBegin()) { throw new \RuntimeException('Correction requires a healthy owned transaction.'); }
    }
    private function transaction(callable $work): array
    {
        $this->begin();
        try {
            $result = $work();
            if (!$this->db->transStatus() || !$this->db->transCommit()) { throw new \RuntimeException('Unable to commit invoice correction.'); }
            return $result;
        } catch (\Throwable $error) { $this->db->transRollback(); throw $error; }
    }
    /** Child-first writers exist: never block acquiring clinic/parents after finance. */
    private function lockInvoices(int $clinic, array $ids): array
    {
        sort($ids, SORT_NUMERIC); $result = [];
        // Clinic first, followed by sorted invoices using NOWAIT: no lock-cycle wait.
        $q = $this->db->query('SELECT id FROM ' . $this->table('clinics') . ' WHERE id = ? FOR UPDATE NOWAIT', [$clinic]);
        if ($q === false || !$q->getRowArray()) { throw new \DomainException('Clinic is busy or unavailable.'); }
        if (\App\Libraries\ApiRuntimeContext::getUserId() === null && session('is_impersonating') === true) {
            SchedulingAuthorityLocks::acquire($this->db, $clinic, [(int) session('user_id')], platform: true);
        }
        foreach (array_unique($ids) as $id) {
            $row = $this->invoice($clinic, $id, true);
            foreach (['patients' => 'patient_id', 'examinations' => 'examination_id'] as $table => $field) {
                if (empty($row[$field])) { continue; }
                $parent = $this->rows($table, ['clinic_id' => $clinic, 'id' => (int) $row[$field]], true)[0] ?? null;
                if (!$parent || ($table === 'examinations' && (int) $parent['patient_id'] !== (int) $row['patient_id'])) { throw new \DomainException('Invoice parent is unavailable.'); }
            }
            $result[$id] = $row;
        }
        return $result;
    }
    private function sumRows(array $rows, string $field): int
    {
        $total = 0;
        foreach ($rows as $row) { $total = InvoiceCorrectionMoney::sum($total, InvoiceCorrectionMoney::nonNegative($row[$field])); }
        return $total;
    }
    public function position(int $clinic, int $invoice, bool $locked = false, ?string $asOf = null): array
    {
        if ($locked && ((int) $this->db->transDepth < 1 || !$this->db->transStatus())) { throw new \RuntimeException('Locked position requires a healthy transaction.'); }
        if ($asOf !== null && !preg_match('/^\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}:\d{2})?$/D', $asOf)) { throw new \DomainException('Invalid position date.'); }
        if ($asOf !== null && strlen($asOf) === 10) { $asOf .= ' 23:59:59'; }
        $row = $this->invoice($clinic, $invoice, $locked);
        FinanceWebMoney::requireConsistentInvoiceTotal($row);
        $gross = isset($row['total_amount']) ? InvoiceCorrectionMoney::nonNegative($row['total_amount']) : InvoiceCorrectionMoney::sum(InvoiceCorrectionMoney::nonNegative($row['amount']), -InvoiceCorrectionMoney::nonNegative($row['discount_amount'] ?? 0), InvoiceCorrectionMoney::nonNegative($row['tax_amount'] ?? 0));
        $payments = $this->rows('finance_payments', ['clinic_id' => $clinic, 'finance_id' => $invoice], $locked, $asOf, 'payment_date');
        $cash = 0; $adjustments = 0;
        foreach ($payments as $payment) {
            $amount = InvoiceCorrectionMoney::nonNegative($payment['amount']);
            switch ($payment['type']) {
                case 'payment': $cash = InvoiceCorrectionMoney::sum($cash, $amount); break;
                case 'refund': case 'void': $cash = InvoiceCorrectionMoney::sum($cash, -$amount); break;
                case 'adjustment': $adjustments = InvoiceCorrectionMoney::sum($adjustments, $amount); break;
                default: throw new \DomainException('Unsupported settlement history requires review.');
            }
        }
        $corrections = $outgoing = $incoming = [];
        $credits = $increases = 0;
        if ($this->supportsSchema()) {
            $corrections = $this->rows('invoice_corrections', ['clinic_id' => $clinic, 'finance_id' => $invoice], $locked, $asOf, 'issued_at');
            foreach ($corrections as $document) {
                if ($document['document_mode'] === 'operational_debit') {
                    $debit = InvoiceCorrectionMoney::cents($document['amount_base']);
                    if ($debit >= 0 || $debit !== InvoiceCorrectionMoney::cents($document['amount_original'])) {
                        throw new \DomainException('Invalid increase document.');
                    }
                    $increases = InvoiceCorrectionMoney::sum($increases, -$debit);
                } else {
                    if (!in_array($document['document_mode'], ['operational','internal'], true)) {
                        throw new \DomainException('Unrecognized correction document.');
                    }
                    InvoiceCorrectionMoney::nonNegative($document['amount_original']);
                    $credits = InvoiceCorrectionMoney::sum($credits, InvoiceCorrectionMoney::nonNegative($document['amount_base']));
                }
            }
            $gross = InvoiceCorrectionMoney::sum($gross, $increases);
            $outgoing = $this->rows('invoice_credit_applications', ['clinic_id' => $clinic, 'source_finance_id' => $invoice], $locked, $asOf);
            $incoming = $this->rows('invoice_credit_applications', ['clinic_id' => $clinic, 'target_finance_id' => $invoice], $locked, $asOf);
        }
        if ($cash < 0 || InvoiceCorrectionMoney::sum($cash, $adjustments) > $gross) { throw new \DomainException('Inconsistent settlement history requires reconciliation.'); }
        $links = [];
        if ($this->db->tableExists(ReceiptAllocation::TABLE)) {
            $links = $this->rows(ReceiptAllocation::TABLE, ['clinic_id'=>$clinic, 'invoice_id'=>$invoice], $locked, $asOf, 'business_date');
        }
        $legacy = false;
        if (!$payments && $asOf === null) {
            $cached = InvoiceCorrectionMoney::nonNegative($row['amount_paid'] ?? 0);
            if ($cached > 0 && $cached >= $gross && ($row['payment_status'] ?? '') === 'paid') { $adjustments = $cached; $legacy = true; }
            elseif ($cached === 0 && in_array($row['payment_status'] ?? '', ['paid','partial'], true) && ($links || ($row['payment_status'] === 'paid' && $this->hasEffects($clinic, $invoice, $locked)))) {
                // Proven credit funding may leave a stale paid/zero-cash cache. Derive below; invent no cash.
            }
            elseif ($cached > 0 || !in_array($row['payment_status'] ?? '', ['pending', 'overdue', 'unpaid', 'cancelled'], true)) { throw new \DomainException('Unledgered historical settlement requires reconciliation.'); }
        }
        $outgoing = $this->activeApplications($clinic, $outgoing, $locked, $asOf);
        $incoming = $this->activeApplications($clinic, $incoming, $locked, $asOf);
        $allocated = 0;
        foreach ($links as $link) {
            if (($link['currency'] ?? null) !== $row['currency']) {
                throw new \DomainException('Receipt link currency requires reconciliation.');
            }
            $allocated = InvoiceCorrectionMoney::sum($allocated, InvoiceCorrectionMoney::cents($link['amount_base']));
        }
        $position = InvoiceCorrectionPosition::calculate($gross, $credits, $cash, $adjustments, $this->sumRows($outgoing, 'amount_base'), InvoiceCorrectionMoney::sum($allocated, $this->sumRows($incoming, 'amount_base')));
        $position = self::settlementFields($position);
        return $position + ['increases'=>InvoiceCorrectionMoney::decimal($increases), 'has_ledger' => count($payments) > 0, 'legacy_unproven_cash' => $legacy, 'original' => $row, 'payments' => $payments, 'corrections' => $corrections, 'outgoing' => $outgoing, 'incoming' => $incoming];
    }
    private static function settlementFields(array $position): array
    {
        foreach (['total_amount' => 'gross', 'ledger_settled' => 'effective_settlement', 'remaining_base' => 'outstanding', 'base_settled_before' => 'effective_settlement', 'credited_base' => 'credits', 'incoming_base' => 'incoming_allocations', 'outgoing_base' => 'outgoing_allocations', 'patient_credit_base' => 'patient_credit', 'net_cash_base' => 'cash_net'] as $alias => $source) {
            $position[$alias] = $position[$source]; $position[$alias . '_cents'] = $position[$source . '_cents'];
        }
        // Historical amount_paid remains cash plus noncash settlement; applications are separate.
        $position['ledger_settled_cents'] = InvoiceCorrectionMoney::sum($position['cash_net_cents'], $position['noncash_adjustments_cents']);
        $position['ledger_settled'] = InvoiceCorrectionMoney::decimal($position['ledger_settled_cents']);
        $position['base_settled_before_cents'] = $position['ledger_settled_cents'];
        $position['base_settled_before'] = $position['ledger_settled'];
        $position['refundable_base_cents'] = max(0, $position['cash_net_cents'] - $position['outgoing_allocations_cents']);
        $position['refundable_base'] = InvoiceCorrectionMoney::decimal($position['refundable_base_cents']);
        return $position;
    }

    private function refreshPosition(int $clinic, int $invoice): array
    {
        $position = $this->position($clinic, $invoice, true);
        (new ProviderEarnings($this->db))->refresh($clinic, $invoice, $position);
        return $position;
    }

    private function payload(array $input): array
    {
        $amount = InvoiceCorrectionMoney::nonNegative($input['amount_original'] ?? null);
        $reason = $input['reason'] ?? null; $key = $input['idempotency_key'] ?? null;
        if ($amount <= 0 || !is_string($reason) || !preg_match('//u', $reason) || trim($reason) === '' || mb_strlen($reason) > 2000 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $reason)
            || !is_string($key) || !preg_match('/^[A-Za-z0-9._:-]{16,100}$/D', $key)) { throw new \DomainException('A positive amount, reason and unique request identity are required.'); }
        $lines = $input['lines'] ?? [];
        if (!is_array($lines) || count($lines) > 200) { throw new \DomainException('Invalid correction lines.'); }
        $target = $input['destination_patient'] ?? '';
        $transfer = [];
        if ($target !== '') {
            $id = \App\Services\ClinicSchedulingSettings::positiveInt($target, PHP_INT_MAX);
            if (!$id || $lines) throw new \DomainException('Select a patient for the whole invoice.');
            $transfer = ['destination_patient'=>$id];
        }
        if (($input['increase'] ?? '') !== '') {
            if ($input['increase'] !== '1' || $transfer || $lines) throw new \DomainException('Invalid price change.');
            $transfer = ['increase'=>'1'];
        }
        if (($input['price_line'] ?? '') !== '') {
            if (!is_string($input['price_line']) || isset($transfer['destination_patient']) || $lines) {
                throw new \DomainException('Invalid line selection.');
            }
            $transfer['price_line'] = $input['price_line'];
        }
        return $transfer + ['amount_original' => InvoiceCorrectionMoney::decimal($amount), 'reason' => trim($reason), 'idempotency_key' => $key, 'lines' => $lines];
    }
    private function hash(array $value): string { return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)); }
    private function rate(array $row): string
    {
        $currency = (string) ($row['currency'] ?? ''); $rate = (string) ($row['exchange_rate'] ?? '');
        if (!preg_match('/^[A-Z]{3}$/D', $currency) || !preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,8})?$/D', $rate) || self::rateFactor($rate) <= 0) { throw new \DomainException('Historical currency or exchange rate requires reconciliation.'); }
        return $rate;
    }
    private static function rateFactor(string $rate): int
    {
        $parts = explode('.', $rate);
        return (int) $parts[0] * 100000000 + (int) str_pad($parts[1] ?? '', 8, '0');
    }
    private function toBase(int $original, string $rate): int
    {
        $factor = self::rateFactor($rate);
        if ($factor <= 0 || $original > intdiv(PHP_INT_MAX - 50000000, $factor)) { throw new \DomainException('Exchange amount exceeds supported exact range.'); }
        $base = intdiv($original * $factor + 50000000, 100000000);
        if ($base <= 0 || $base > InvoiceCorrectionMoney::MAX_CENTS) { throw new \DomainException('Credit is below base precision or outside supported range.'); }
        return $base;
    }
    private function state(int $clinic, int $invoice, bool $locked): array
    {
        $position = $this->position($clinic, $invoice, $locked);
        $providers = $this->db->tableExists('provider_payouts') ? $this->rows('provider_payouts', ['clinic_id' => $clinic, 'finance_id' => $invoice], $locked) : [];
        $payments = $this->rows('provider_payout_payments', [
            'clinic_id' => $clinic, 'provider_payout_id' => array_column($providers, 'id'),
        ], $locked);
        $clinical = $this->db->tableExists('clinical_charge_lines') ? $this->rows('clinical_charge_lines', ['clinic_id' => $clinic, 'finance_id' => $invoice], $locked) : [];
        return ['position' => $position, 'providers' => $providers, 'provider_payments' => $payments, 'clinical_lines' => $clinical];
    }
    /** New mutations cannot revive a cancelled invoice; history and explicit returns remain readable. */
    private function assertMutableInvoice(array $row): void
    {
        if (($row['payment_status'] ?? null) === 'cancelled') {
            throw new \DomainException('Invoice is cancelled and cannot receive new corrections or credit funding.');
        }
    }
    private function reviewState(int $clinic, int $invoice): array
    {
        $unit = (new FinanceBookedCurrency($this->db))->requireCompatible($clinic, $invoice);
        $state = $this->state($clinic, $invoice, true);
        $state['source_review'] = (new MoneyTrailService($this->db))->correctionReview($state['position']['original'], true);
        return ['booked_unit' => $unit] + $state;
    }

    /** An independent financial charge may move. Clinical work, agreements and cash stay put. */
    public function transferAmount(array $position, int $actor, ?array $state = null): ?string
    {
        $row = $position['original'];
        if (!$position['corrected_charge_cents'] || $position['noncash_adjustments_cents']
            || $row['payment_status'] === 'cancelled' || !empty($row['examination_id'])
            || !empty($row['source_entity_type']) || !empty($row['source_entity_id'])
            || in_array($row['service_type'] ?? '', ['treatment','procedure'], true)
            || !empty($row['deleted_at'])) return null;
        $clinic = (int)$row['clinic_id'];
        $access = new PermissionService($this->db);
        $today = $this->businessNow($clinic)->format('Y-m-d');
        if (!$access->hasPermission($actor, 'patients', 'view') || !$access->hasPermission($actor, 'finance', 'view')
            || (!ReceiptReplacement::mayCorrectOthers($access, $actor)
                && ((int)$row['created_by'] !== $actor || $row['transaction_date'] !== $today))) return null;
        foreach (['clinical_lines'=>'clinical_charge_lines','providers'=>'provider_payouts'] as $key=>$table) {
            if ($state !== null ? $state[$key] : ($this->db->tableExists($table) && $this->db->table($table)
                ->where(['clinic_id'=>$clinic,'finance_id'=>$row['id']])->countAllResults())) return null;
        }
        $unit = $state['booked_unit'] ?? (new FinanceBookedCurrency($this->db))->documentUnit($clinic, (int)$row['id']);
        if (self::canPriceInBookedUnit($row, $unit)) return $position['corrected_charge'];
        if ((float)($position['increases'] ?? 0) > 0 || !$unit || $row['currency'] === $unit || empty($row['amount_original'])) return null;
        $original = InvoiceCorrectionMoney::nonNegative($row['amount_original']) - $this->sumRows($position['corrections'], 'amount_original');
        return $original > 0 && $this->toBase($original, $this->rate($row)) === $position['corrected_charge_cents']
            ? InvoiceCorrectionMoney::decimal($original) : null;
    }

    private function transferPatients(int $clinic, int $actor, array $payload, array $state): array
    {
        $from = (int)$state['position']['original']['patient_id'];
        $to = $payload['destination_patient'];
        if ($from === $to || $this->transferAmount($state['position'], $actor, $state) !== $payload['amount_original']) {
            throw new \DomainException('Review the current invoice and its source.');
        }
        $patients = $this->transferPair($clinic, $from, $to, true);
        if (!$patients) throw new \DomainException('Patient unavailable.');
        $label = static fn(array $patient) => trim($patient['first_name'].' '.$patient['last_name']).' · '.$patient['patient_id'];
        return ['from'=>$label($patients[$from]), 'to'=>$label($patients[$to])];
    }

    /** Restore a choice only. Preview and issue still recheck the pair under lock. */
    public function transferForm(array $position, int $actor, ?int $to): array
    {
        $amount = $this->transferAmount($position, $actor);
        if ($amount === null || !$to) return ['amount'=>$amount];
        $row = $position['original'];
        $patients = $this->transferPair((int)$row['clinic_id'], (int)$row['patient_id'], $to, false);
        return ['amount'=>$amount, 'destination'=>$patients[$to] ?? null];
    }

    private function transferPair(int $clinic, int $from, int $to, bool $lock): array
    {
        if ($from === $to || min($clinic, $from, $to) < 1) return [];
        $patients = [];
        foreach ($this->rows('patients', ['clinic_id'=>$clinic, 'id'=>[$from,$to]], $lock) as $patient) {
            if ((int)$patient['clinic_id'] === $clinic && $patient['status'] === 'active' && empty($patient['deleted_at'])) {
                $patients[$patient['id']] = array_intersect_key($patient, array_flip(['id','first_name','last_name','patient_id']));
            }
        }
        return isset($patients[$from], $patients[$to]) ? $patients : [];
    }

    private function reissue(int $clinic, int $actor, array $payload, array $preview, string $issueDay): int
    {
        $source = $preview['invoice'];
        $fields = [
            'clinic_id'=>$clinic, 'created_by'=>$actor, 'patient_id'=>$payload['destination_patient'], 'transaction_date'=>$issueDay,
            'transaction_type'=>'invoice', 'payment_status'=>'pending', 'service_type'=>'other',
            'amount'=>$preview['amount_base'], 'amount_original'=>$payload['amount_original'],
            'amount_paid'=>'0.00', 'balance_due'=>$preview['amount_base'],
        ] + array_intersect_key($source, array_flip(['due_date','currency','exchange_rate','payment_method']));
        $model = new \App\Models\FinanceModel($this->db);
        if (!$model->insert($fields)) throw new \RuntimeException('Invoice transfer failed.');
        $id = (int)$model->getInsertID();
        $saved = $this->invoice($clinic, $id, true);
        if ((int)$saved['patient_id'] !== $payload['destination_patient'] || $saved['transaction_date'] !== $issueDay
            || $saved['total_amount'] !== $preview['amount_base']) {
            throw new \RuntimeException('Replacement invoice mismatch.');
        }
        $this->audit($clinic, $actor, 'create', $id, ['booked_currency'=>$preview['booked_unit'],
            'source_finance_id'=>$source['id'], 'request_hash'=>$preview['request_hash'], 'finance_after'=>$saved]);
        return $id;
    }

    public function priceLines(array $position, ?string $unit): array
    {
        if (!$this->db->tableExists('clinical_charge_lines')) return [];
        $row = $position['original'];
        $lines = $this->rows('clinical_charge_lines', ['clinic_id'=>$row['clinic_id'], 'finance_id'=>$row['id']]);
        return InvoiceLinePrices::current($position, $lines, $unit);
    }

    public function mayChangePrice(array $invoice, int $actor): bool
    {
        return ((int)($invoice['created_by'] ?? 0) === $actor && $actor > 0
                && ($invoice['transaction_date'] ?? null) === $this->businessNow((int)$invoice['clinic_id'])->format('Y-m-d'))
            || ReceiptReplacement::manager(new PermissionService($this->db), $actor);
    }

    private function previewState(int $clinic, int $invoice, int $actor, array $payload, ?array $state = null): array
    {
        $state ??= $this->reviewState($clinic, $invoice);
        $row = $state['position']['original'];
        $this->assertMutableInvoice($row);
        if (isset($payload['destination_patient'])) {
            $state['transfer'] = $this->transferPatients($clinic, $actor, $payload, $state);
        }
        $base = $this->toBase(InvoiceCorrectionMoney::cents($payload['amount_original']), $this->rate($row));
        $increase = isset($payload['increase']);
        if ($increase && (!self::canPriceInBookedUnit($row, $state['booked_unit']) || $state['position']['legacy_unproven_cash'])) {
            throw new \DomainException('Cannot increase a charge without verified currency and settlement.');
        }
        if (!$increase && $base > $state['position']['gross_cents'] - $state['position']['credits_cents']) { throw new \DomainException('Credit exceeds the original uncredited amount.'); }
        $factor = self::rateFactor($this->rate($row));
        $gross = $state['position']['gross_cents'];
        if ($gross > intdiv(PHP_INT_MAX - intdiv($factor, 2), 100000000)) { throw new \DomainException('Historical original amount is outside the exact supported range.'); }
        $grossOriginal = intdiv($gross * 100000000 + intdiv($factor, 2), $factor);
        // This operational gross allocation does not infer a tax rebate or alter historical FX.
        $priorOriginal = $this->sumRows(array_filter($state['position']['corrections'],
            static fn($doc) => $doc['document_mode'] !== 'operational_debit'), 'amount_original');
        if (!$increase && InvoiceCorrectionMoney::cents($payload['amount_original']) > $grossOriginal - $priorOriginal) { throw new \DomainException('Credit exceeds uncredited original-currency gross.'); }

        $change = [];
        if (isset($payload['price_line'])) {
            $line = InvoiceLinePrices::selected($state, $payload['price_line']);
            $after = InvoiceCorrectionMoney::cents($line['before']) + ($increase ? $base : -$base);
            if ($after < 0) throw new \DomainException('Reduction exceeds the selected price.');
            $change['line_price'] = $line + ['after'=>InvoiceCorrectionMoney::decimal($after)];
        }
        $lineOriginal = 0; $lineBase = 0;
        foreach ($payload['lines'] as $line) {
            if (!is_array($line)) { throw new \DomainException('Invalid correction line.'); }
            $original = InvoiceCorrectionMoney::nonNegative($line['amount_original'] ?? null);
            if ($original <= 0 || !is_string($line['description'] ?? null) || trim($line['description']) === '' || mb_strlen($line['description']) > 2000 || !preg_match('//u', $line['description'])) { throw new \DomainException('Correction lines require a description and positive amount.'); }
            $lineOriginal = InvoiceCorrectionMoney::sum($lineOriginal, $original); $lineBase = InvoiceCorrectionMoney::sum($lineBase, $this->toBase($original, $this->rate($row)));
            if (!empty($line['clinical_charge_line_id'])) {
                $matches = array_filter($state['clinical_lines'], static fn ($clinical) => (int) $clinical['id'] === (int) $line['clinical_charge_line_id']);
                if (count($matches) !== 1) { throw new \DomainException('Clinical line does not belong to the original invoice.'); }
            }
        }
        if ($payload['lines'] && ($lineOriginal !== InvoiceCorrectionMoney::cents($payload['amount_original']) || $lineBase !== $base)) { throw new \DomainException('Correction lines do not exactly match the document amount and historical exchange rate.'); }
        $before = $state['position'];
        $projected = InvoiceCorrectionPosition::calculate(
            InvoiceCorrectionMoney::sum($before['gross_cents'], $increase ? $base : 0),
            InvoiceCorrectionMoney::sum($before['credits_cents'], $increase ? 0 : $base), $before['cash_net_cents'], $before['noncash_adjustments_cents'], $before['outgoing_allocations_cents'], $before['incoming_allocations_cents']);
        $impact = array_map(static fn($row) => $row + ProviderEarnings::projection($row, $projected), $state['providers']);
        return $change + ['source_review'=>$state['source_review'], 'transfer'=>$state['transfer'] ?? null, 'booked_unit' => $state['booked_unit'], 'projected_position' => $projected, 'invoice' => $row, 'position' => $state['position'], 'source_hash' => $this->hash([$state, $payload]), 'request_hash' => $this->hash($payload), 'provider_impact' => ['allocations' => $impact, 'payments' => $state['provider_payments'], 'policy' => 'preserve_payments_and_agreements'], 'requires_manager_approval' => count($state['providers']) > 0, 'amount_base' => InvoiceCorrectionMoney::decimal($base), 'clinical_lines' => $state['clinical_lines']];
    }
    public function preview(int $clinic, int $invoice, int $actor, array $input): array
    {
        $this->assertEnabled(); $this->authorize($clinic, $actor, 'edit');
        return $this->transaction(function () use ($clinic, $invoice, $actor, $input) {
            $rows = $this->lockInvoices($clinic, [$invoice]);
            $this->authorize($clinic, $actor, 'edit');
            if (($input['destination_patient'] ?? '') === '' && !$this->mayChangePrice($rows[$invoice], $actor)) {
                throw new \DomainException('Invoice outside correction scope.');
            }
            $state = $this->reviewState($clinic, $invoice);
            if (isset($input['new_total'])) {
                if (!is_string($input['reviewed_total'] ?? null) || !is_string($input['new_total'])
                    || !self::canPriceInBookedUnit($rows[$invoice], $state['booked_unit']) || ($input['amount_original'] ?? '') !== '') {
                    throw new \DomainException('Use the original currency correction.');
                }
                if (($input['price_line'] ?? '') === '' && !empty($state['source_review']['charges'])) {
                    throw new \DomainException('Choose the affected line or explicitly select the invoice.');
                }
                if (($input['price_line'] ?? '') === 'invoice') unset($input['price_line']);
                unset($input['increase']);
                if (($input['price_line'] ?? '') !== '') {
                    $line = InvoiceLinePrices::selected($state, $input['price_line']);
                    $next = $state['position']['corrected_charge_cents'] - InvoiceCorrectionMoney::cents($line['before'])
                        + InvoiceCorrectionMoney::nonNegative($input['new_total']);
                    if ($next < 0) throw new \UnderflowException('Invoice discount exceeds revised prices.');
                    $input['new_total'] = InvoiceCorrectionMoney::decimal($next);
                }
                $input = InvoiceCorrectionPosition::priceChange(
                    $state['position'], $input['reviewed_total'], $input['new_total']
                ) + $input;
            }
            $payload = $this->payload($input);
            return $this->previewState($clinic, $invoice, $actor, $payload, $state) + ['amount_original'=>$payload['amount_original'], 'increase'=>$payload['increase'] ?? ''];
        });
    }

    public static function canPriceInBookedUnit(array $row, ?string $unit): bool
    {
        return in_array($unit, FinanceBookedCurrency::UNITS, true) && $row['currency'] === $unit
            && preg_match('/^1(?:\.0{1,8})?$/D', (string)($row['exchange_rate'] ?? '')) === 1;
    }
    private function insert(string $table, array $row): int
    {
        if (!$this->db->table($table)->insert($row)) { throw new \RuntimeException('Unable to persist correction history.'); }
        return (int) $this->db->insertID();
    }
    private function audit(int $clinic, int $actor, string $action, int $invoice, array $metadata): void
    {
        if (!(new \App\Models\ActivityLogModel($this->db))->insert([
            'clinic_id'=>$clinic, 'user_id'=>$actor, 'action'=>$action, 'entity_type'=>'finance', 'entity_id'=>$invoice,
            'description'=>'Operational invoice correction', 'metadata'=>json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at'=>$this->businessNow($clinic)->format('Y-m-d H:i:s'),
        ])) throw new \RuntimeException('Correction audit failed.');
    }
    private function assertReminderIdle(int $clinic, array $invoiceIds): void
    {
        $reminders = new InvoiceReminderService($this->db);
        foreach (array_unique($invoiceIds) as $invoiceId) {
            $reminders->assertNoProcessingForMutation($clinic, (int) $invoiceId);
        }
    }
    private function assertSource(array $input, string $actual): void
    {
        if (!is_string($input['source_hash'] ?? null) || !hash_equals($actual, $input['source_hash'])) { throw new \DomainException('Financial state changed. Refresh the preview and obtain any required approval again.'); }
    }
    public function approve(int $clinic, int $invoice, int $actor, array $input): array
    {
        $this->assertEnabled(); $this->authorize($clinic, $actor, 'approve_corrections');
        return $this->transaction(function () use ($clinic, $invoice, $actor, $input) {
            $this->lockInvoices($clinic, [$invoice]); $this->authorize($clinic, $actor, 'approve_corrections'); $preview = $this->previewState($clinic, $invoice, $actor, $this->payload($input)); $this->assertSource($input, $preview['source_hash']);
            if (!$preview['requires_manager_approval']) { throw new \DomainException('This correction does not require provider approval.'); }
            $id = $this->insert('invoice_correction_approvals', ['clinic_id' => $clinic, 'finance_id' => $invoice, 'patient_id' => $preview['invoice']['patient_id'], 'manager_id' => $actor, 'request_hash' => $preview['request_hash'], 'source_hash' => $preview['source_hash'], 'created_at' => $this->businessNow($clinic)->format('Y-m-d H:i:s'), 'expires_at' => $this->instant()->setTimezone(new \DateTimeZone('UTC'))->modify('+15 minutes')->format('Y-m-d H:i:s')]);
            $this->audit($clinic, $actor, 'invoice_correction_approved', $invoice, ['approval_id' => $id, 'source_hash' => $preview['source_hash'], 'request_hash' => $preview['request_hash']]);
            return ['approval_id' => $id, 'source_hash' => $preview['source_hash']];
        });
    }
    private function nextNumber(int $clinic): string
    {
        $year = (int) $this->businessNow($clinic)->format('Y');
        $sql = 'INSERT INTO ' . $this->table('invoice_correction_sequences') . ' (clinic_id, sequence_year, next_value) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE next_value = next_value';
        if ($this->db->query($sql, [$clinic, $year]) === false) { throw new \RuntimeException('Unable to lock operational document sequence.'); }
        $q = $this->db->query('SELECT next_value FROM ' . $this->table('invoice_correction_sequences') . ' WHERE clinic_id = ? AND sequence_year = ? FOR UPDATE', [$clinic, $year]);
        $sequence = $q === false ? null : $q->getRowArray(); $number = (int) ($sequence['next_value'] ?? 0);
        if ($number <= 0 || $number >= PHP_INT_MAX || !$this->db->table('invoice_correction_sequences')->where('clinic_id', $clinic)->where('sequence_year', $year)->update(['next_value' => $number + 1])) { throw new \RuntimeException('Operational document sequence is unavailable.'); }
        return 'OCN-' . $year . '-' . str_pad((string) $number, 8, '0', STR_PAD_LEFT);
    }
    public function issue(int $clinic, int $invoice, int $actor, array $input): array
    {
        $this->assertEnabled(); $this->authorize($clinic, $actor, 'edit'); $this->authorize($clinic, $actor, 'create'); $payload = $this->payload($input);
        return $this->transaction(function () use ($clinic, $invoice, $actor, $input, $payload) {
            $locked = $this->lockInvoices($clinic, [$invoice]); $this->authorize($clinic, $actor, 'edit'); $this->authorize($clinic, $actor, 'create');
            $existing = $this->rows('invoice_corrections', ['clinic_id' => $clinic, 'idempotency_key' => $payload['idempotency_key']], true)[0] ?? null;
            if ($existing) {
                if ((int) $existing['finance_id'] !== $invoice || (int)$existing['created_by'] !== $actor || !hash_equals($existing['request_hash'], $this->hash($payload))) { throw new \DomainException('This request identity was already used for a different correction.'); }
                $snapshot = json_decode($existing['snapshot_json'], true, 512, JSON_THROW_ON_ERROR);
                // Replay the issued result, never a position derived from later receipts or edits.
                $after = $snapshot['position_after'] ?? null;
                $replacement = $snapshot['replacement_finance_id'] ?? null;
                if ((int)($snapshot['invoice']['id'] ?? 0) !== $invoice
                    || (int)($snapshot['invoice']['clinic_id'] ?? 0) !== $clinic
                    || !is_array($after) || isset($payload['destination_patient']) !== ($replacement !== null)
                    || ($replacement !== null && (!is_int($replacement) || $replacement < 1))) {
                    throw new \DomainException('Incomplete correction evidence.');
                }
                $issued = InvoiceCorrectionPosition::fromSnapshot($after);
                return ['replacement_finance_id'=>$replacement, 'id'=>(int)$existing['id'],
                    'document_number'=>$existing['document_number'], 'position'=>self::settlementFields($issued),
                    'review_required'=>FinanceWebMoney::conflictingInvoiceTotal($locked[$invoice]), 'idempotent'=>true];
            }
            if (!isset($payload['destination_patient']) && !$this->mayChangePrice($locked[$invoice], $actor)) {
                throw new \DomainException('Invoice outside correction scope.');
            }
            if (!FinanceWebMoney::valid($input['amount_original'])) throw new \DomainException('Invalid correction precision.');
            $this->assertReminderIdle($clinic, [$invoice]);
            $preview = $this->previewState($clinic, $invoice, $actor, $payload); $this->assertSource($input, $preview['source_hash']); $approvedBy = null; $approvalId = null;
            if ($preview['requires_manager_approval']) {
                $approvalId = filter_var($input['approval_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $approval = $approvalId ? ($this->rows('invoice_correction_approvals', ['clinic_id' => $clinic, 'id' => $approvalId, 'finance_id' => $invoice], true)[0] ?? null) : null;
                if (!$approval || $approval['expires_at'] <= $this->instant()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') || !hash_equals($approval['source_hash'], $preview['source_hash']) || !hash_equals($approval['request_hash'], $preview['request_hash'])) { throw new \DomainException('Current manager approval is required for this provider-linked correction.'); }
                $approvedBy = (int) $approval['manager_id'];
                if ($approvedBy === $actor) {
                    $this->authorize($clinic, $actor, 'approve_corrections');
                } else {
                    $this->assertCurrentRolePermission($clinic, $approvedBy, 'approve_corrections');
                }
            }
            FinancePeriod::requireOpen($this->db, $clinic, $preview['invoice']['transaction_date'] ?? null);
            $now = $this->businessNow($clinic)->format('Y-m-d H:i:s'); $number = $this->nextNumber($clinic); $row = $preview['invoice'];
            // Prior documents already retain their own snapshots. Nesting those here doubles history on each edit.
            $before = $preview['position'];
            foreach ($before['corrections'] as &$prior) unset($prior['snapshot_json']);
            unset($prior);
            $link = isset($payload['destination_patient'])
                ? ['replacement_finance_id'=>$this->reissue($clinic, $actor, $payload, $preview, substr($now, 0, 10))] : [];
            if (isset($preview['line_price'])) $link['line_price'] = $preview['line_price'];
            // An older reader must reject an unfamiliar increase, never count it as a credit.
            $mode = isset($payload['increase']) ? 'operational_debit' : 'operational';
            $sign = isset($payload['increase']) ? '-' : '';
            $id = $this->insert('invoice_corrections', ['clinic_id' => $clinic, 'finance_id' => $invoice, 'patient_id' => $row['patient_id'], 'document_number' => $number, 'amount_base' => $sign . $preview['amount_base'], 'amount_original' => $sign . $payload['amount_original'], 'currency' => $row['currency'], 'exchange_rate' => $this->rate($row), 'reason' => $payload['reason'], 'idempotency_key' => $payload['idempotency_key'], 'request_hash' => $preview['request_hash'], 'source_hash' => $preview['source_hash'], 'snapshot_json' => json_encode($link + ['invoice' => $row, 'provider_impact' => $preview['provider_impact'], 'position_before' => $before, 'booked_unit' => $preview['booked_unit'], 'position_after' => $preview['projected_position'], 'clinical_lines' => $preview['clinical_lines'], 'document_mode' => $mode, 'tax_notice' => 'Not a validated fiscal document'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'document_mode' => $mode, 'created_by' => $actor, 'approved_by' => $approvedBy, 'approval_id' => $approvalId, 'issued_at' => $now, 'created_at' => $now]);
            $lines = $payload['lines'] ?: [['clinical_charge_line_id'=>$preview['line_price']['id'] ?? null, 'description' => $payload['reason'], 'amount_original' => $payload['amount_original']]];
            foreach ($lines as $line) { $this->insert('invoice_correction_lines', ['clinic_id' => $clinic, 'correction_id' => $id, 'clinical_charge_line_id' => empty($line['clinical_charge_line_id']) ? null : (int) $line['clinical_charge_line_id'], 'description' => trim($line['description']), 'amount_original' => $sign . InvoiceCorrectionMoney::decimal(InvoiceCorrectionMoney::cents($line['amount_original'])), 'amount_base' => $sign . InvoiceCorrectionMoney::decimal($this->toBase(InvoiceCorrectionMoney::cents($line['amount_original']), $this->rate($row))), 'tax_base' => '0.00', 'tax_original' => '0.00', 'created_at' => $now]); }
            $this->audit($clinic, $actor, 'invoice_correction_issued', $invoice, $link + [
                'correction_id'=>$id, 'document_number'=>$number, 'request_hash'=>$preview['request_hash'],
                'provider_payments_preserved'=>true, 'booked_currency'=>$preview['booked_unit'],
                'document_mode'=>$mode, 'price_before'=>$before['corrected_charge'], 'price_after'=>$preview['projected_position']['corrected_charge'],
                'reason'=>$payload['reason'],
            ]);
            return $link + ['id' => $id, 'document_number' => $number, 'position' => $this->refreshPosition($clinic, $invoice), 'idempotent' => false];
        });
    }
    public function listForInvoice(int $clinic, int $invoice): array
    {
        $this->invoice($clinic, $invoice); return $this->supportsSchema() ? $this->rows('invoice_corrections', ['clinic_id' => $clinic, 'finance_id' => $invoice]) : [];
    }
    public function getDocument(int $clinic, int $correction): array
    {
        $row = $this->correction($clinic, $correction);
        $state = $this->state($clinic, (int) $row['finance_id'], false);
        $lines = $this->rows('invoice_correction_lines', ['clinic_id' => $clinic, 'correction_id' => $correction]);
        $snapshot = json_decode($row['snapshot_json'], true, 512, JSON_THROW_ON_ERROR);
        $applications = $this->rows('invoice_credit_applications', ['clinic_id' => $clinic, 'correction_id' => $correction]);
        $returns = $this->returnsByApplication($clinic, $applications);
        foreach ($applications as &$application) {
            $application['return_history'] = $returns[$application['id']] ?? [];
        }
        unset($application);
        return array_merge($row, ['correction' => $row, 'lines' => $lines, 'snapshot' => $snapshot,
            'invoice' => $snapshot['invoice'], 'position' => $state['position'], 'source_hash' => $this->hash($state),
            'applications' => $applications]);
    }
    public function creditControls(int $clinicId, array $document, bool $write): array
    {
        $used = array_column($document['applications'], 'target_finance_id');
        $references = $used ? array_column($this->db->table('finances')->select('id, transaction_id')
            ->where(['clinic_id'=>$clinicId, 'patient_id'=>$document['position']['original']['patient_id'], 'transaction_type'=>'invoice'])
            ->whereIn('id', $used)->get()->getResultArray(), 'transaction_id', 'id') : [];
        $position = $document['position'];
        $controls = compact('references');
        if (!$write || $position['original']['payment_status'] === 'cancelled') return $controls;
        try {
            $available = self::availableCredit($document);
            if (!$available) return $controls;
            $options = $this->replacementOptions($clinicId, $position);
            if (!empty($options['creditUnavailable'])) return $controls + $options;
            $linked = $options['linkedTargets'];
            $suggested = null;
            if (count($linked) === 1 && self::canPriceInBookedUnit($position['original'], $options['unit'])) {
                $due = InvoiceCorrectionMoney::nonNegative($linked[0]['balance_due']);
                $suggested = InvoiceCorrectionMoney::decimal(min($due, $available));
            }
            return $controls + $options + [
                'canApply' => true, 'suggestedAmount' => $suggested,
                'creditLimit' => InvoiceCorrectionMoney::decimal($available).' '.$options['unit'],
            ];
        } catch (\DomainException) {
            return $controls + ['creditUnavailable'=>true];
        }
    }

    /** Respect both the tender and booked limits after each rounded application. */
    private static function availableCredit(array $document): int
    {
        $correction = $document['correction'];
        if ($correction['document_mode'] === 'operational_debit') return 0;
        $remaining = InvoiceCorrectionMoney::nonNegative($correction['amount_base']);
        $original = InvoiceCorrectionMoney::nonNegative($correction['amount_original']);
        foreach ($document['applications'] as $use) {
            if ($use['return_history']) continue;
            $remaining -= InvoiceCorrectionMoney::nonNegative($use['amount_base']);
            $original -= InvoiceCorrectionMoney::nonNegative($use['amount_original']);
        }
        $position = $document['position'];
        return $original <= 0 ? 0 : max(0, min($remaining, $position['patient_credit_base_cents'], $position['refundable_base_cents']));
    }

    /** Only offer open invoices with verified booking evidence. Recheck under lock on submit. */
    public function replacementOptions(int $clinic, array $position): array
    {
        $source = $position['original'];
        if ((int)$source['clinic_id'] !== $clinic || $source['payment_status'] === 'cancelled') return [];
        try {
            $money = new FinanceBookedCurrency($this->db);
            $unit = $money->reportingUnit($clinic);
            if (!$unit || !$this->supportsSchema()) return ['creditUnavailable'=>true];
            $rows = $this->db->table('finances f')
                ->select('f.id, f.transaction_id, f.transaction_date, f.created_at, l.source_finance_id')
                ->join('invoice_replacement_links l', 'l.clinic_id=f.clinic_id AND l.target_finance_id=f.id', 'left')
                ->where(['f.clinic_id'=>$clinic, 'f.patient_id'=>$source['patient_id'], 'f.transaction_type'=>'invoice',
                    'f.currency'=>$source['currency'], 'f.exchange_rate'=>$this->rate($source)])
                ->where('f.id !=', $source['id'])->where('f.payment_status !=', 'cancelled')
                ->groupStart()->where('l.source_finance_id', null)->orWhere('l.source_finance_id', $source['id'])->groupEnd()
                ->orderBy('f.transaction_date', 'DESC')->orderBy('f.id', 'DESC')->get()->getResultArray();
            $valid = $money->compatibleActions($clinic, [$source, ...$rows], $unit);
            if (empty($valid[$source['id']])) return ['creditUnavailable'=>true];
            $balances = (new InvoiceCorrectionReadService($this->db))->replacementBalances($clinic, array_column($rows, 'id'));
            $affected = (new MoneyTrailService($this->db))->affectedIds($clinic, array_column($rows, 'id'));
            $options = ['unit'=>$unit, 'targets'=>[], 'linkedTargets'=>[]];
            foreach ($rows as $row) {
                $id = $row['id'];
                if (!isset($balances[$id]) || empty($valid[$id]) || trim((string)$row['transaction_id']) === '') {
                    $options['incompleteTargets'] = true;
                    continue;
                }
                $due = InvoiceCorrectionMoney::nonNegative($balances[$id]);
                if ($due) $options[$row['source_finance_id'] ? 'linkedTargets' : 'targets'][] =
                    $row + ['source_review'=>isset($affected[$id]), 'balance_due'=>$balances[$id], 'due_label'=>InvoiceCorrectionMoney::decimal($due).' '.$unit];
            }
            if (!empty($options['incompleteTargets']) && !$options['targets'] && !$options['linkedTargets']) {
                return ['creditUnavailable'=>true];
            }
            return $options;
        } catch (\DomainException) {
            return ['creditUnavailable'=>true];
        }
    }

    public function linkReplacement(int $clinic, int $source, int $target, int $actor, bool $forCredit = false): array
    {
        $this->assertEnabled(); $this->authorize($clinic, $actor, 'edit'); $this->authorize($clinic, $actor, 'create');
        if ($source === $target) { throw new \DomainException('A replacement must be a separate invoice.'); }
        return $this->transaction(function () use ($clinic, $source, $target, $actor, $forCredit) {
            $rows = $this->lockInvoices($clinic, [$source, $target]); $this->authorize($clinic, $actor, 'edit'); $this->authorize($clinic, $actor, 'create'); $this->assertMatching($rows[$source], $rows[$target]);
            $existing = $this->rows('invoice_replacement_links', ['clinic_id' => $clinic, 'target_finance_id' => $target], true)[0] ?? null;
            if ($existing) { if ((int) $existing['source_finance_id'] !== $source) { throw new \DomainException('Replacement already belongs to another original invoice.'); } return $existing; }
            $this->assertMutableInvoice($rows[$source]); $this->assertMutableInvoice($rows[$target]);
            if ($forCredit) {
                $currency = new FinanceBookedCurrency($this->db);
                $currency->requireCompatible($clinic, $target, $currency->requireCompatible($clinic, $source));
                if ($this->position($clinic, $target, true)['remaining_base_cents'] <= 0) {
                    throw new \DomainException('Replacement has no balance due.');
                }
            }
            $id = $this->insert('invoice_replacement_links', ['clinic_id' => $clinic, 'source_finance_id' => $source, 'target_finance_id' => $target, 'patient_id' => $rows[$source]['patient_id'], 'currency' => $rows[$source]['currency'], 'created_by' => $actor, 'created_at' => $this->businessNow($clinic)->format('Y-m-d H:i:s')]);
            $this->audit($clinic, $actor, 'invoice_replacement_linked', $source, ['replacement_link_id' => $id, 'target_finance_id' => $target]);
            return ['id' => $id, 'target_finance_id' => $target];
        });
    }
    private function assertMatching(array $source, array $target): void
    {
        if ((int) $source['clinic_id'] !== (int) $target['clinic_id'] || (int) $source['patient_id'] !== (int) $target['patient_id'] || ($source['currency'] ?? '') !== ($target['currency'] ?? '')) { throw new \DomainException('Replacement must belong to the same clinic, patient and currency.'); }
        if (self::rateFactor($this->rate($source)) !== self::rateFactor($this->rate($target))) { throw new \DomainException('Different historical exchange rates require a separately approved exchange workflow.'); }
    }
    private function finishCredit(int $clinic, int $actor, int $source, int $target, int $id, array $before,
        ?string $unit, int $amount, ?int $returnedApplication = null, ?string $reason = null): array
    {
        $position = $this->refreshPosition($clinic, $source);
        $after = $this->refreshPosition($clinic, $target);
        $action = $returnedApplication === null ? 'invoice_credit_applied' : 'invoice_credit_application_returned';
        $metadata = [
            'application_id' => $returnedApplication ?? $id, 'target_finance_id' => $target,
            'amount_base' => InvoiceCorrectionMoney::decimal($amount), 'booked_currency' => $unit,
            'target_reference' => $after['original']['transaction_id'] ?? null,
            'due_before' => $before['remaining_base'], 'due_after' => $after['remaining_base'],
        ];
        if ($returnedApplication !== null) {
            $metadata += ['reversal_id' => $id, 'reason' => trim($reason)];
        }
        $this->audit($clinic, $actor, $action, $source, $metadata);
        return ['id'=>$id, 'position'=>$position, 'target_position'=>$after, 'idempotent'=>false];
    }

    public function allocate(int $clinic, int $correctionId, int $actor, array $input): array
    {
        $this->assertEnabled(); $this->authorize($clinic, $actor, 'edit'); $this->authorize($clinic, $actor, 'create');
        $correction = $this->correction($clinic, $correctionId);
        if ($correction['document_mode'] === 'operational_debit') throw new \DomainException('A price increase provides no credit.');
        $source = (int) $correction['finance_id'];
        $target = filter_var($input['target_finance_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $amount = InvoiceCorrectionMoney::nonNegative($input['amount_original'] ?? null); $key = $input['idempotency_key'] ?? null;
        if (!$target || $source === $target || $amount <= 0 || !is_string($key) || !preg_match('/^[A-Za-z0-9._:-]{16,100}$/D', $key)) { throw new \DomainException('A valid replacement, positive amount and unique application identity are required.'); }
        $payload = ['correction_id' => $correctionId, 'target_finance_id' => $target, 'amount_original' => InvoiceCorrectionMoney::decimal($amount), 'idempotency_key' => $key]; $hash = $this->hash($payload);
        return $this->transaction(function () use ($clinic, $source, $target, $actor, $input, $key, $amount, $hash, $correctionId) {
            $rows = $this->lockInvoices($clinic, [$source, $target]); $this->authorize($clinic, $actor, 'edit'); $this->authorize($clinic, $actor, 'create'); $this->assertMatching($rows[$source], $rows[$target]);
            $existing = $this->rows('invoice_credit_applications', ['clinic_id' => $clinic, 'idempotency_key' => $key], true)[0] ?? null;
            if ($existing) { if (!hash_equals($existing['request_hash'], $hash)) { throw new \DomainException('Application request identity was already used.'); } return $existing + ['idempotent' => true]; }
            if (!FinanceWebMoney::valid($input['amount_original'])) throw new \DomainException('Invalid application precision.');
            $this->assertMutableInvoice($rows[$source]); $this->assertMutableInvoice($rows[$target]);
            $this->assertReminderIdle($clinic, [$source, $target]);
            $currency = new FinanceBookedCurrency($this->db);
            $unit = $currency->requireCompatible($clinic, $target, $currency->requireCompatible($clinic, $source));
            $sourceState = $this->state($clinic, $source, true);
            $correction = array_column($sourceState['position']['corrections'], null, 'id')[$correctionId] ?? null;
            if (!$correction || $correction['document_mode'] === 'operational_debit') {
                throw new \DomainException('Credit document unavailable.');
            }
            json_decode($correction['snapshot_json'], true, 512, JSON_THROW_ON_ERROR);
            $targetPosition = $this->position($clinic, $target, true);
            $this->assertSource($input, $this->hash($sourceState));
            $links = $this->rows('invoice_replacement_links', ['clinic_id' => $clinic, 'source_finance_id' => $source, 'target_finance_id' => $target], true);
            if (count($links) !== 1) { throw new \DomainException('Explicit replacement provenance is required before applying credit.'); }
            $base = $this->toBase($amount, $this->rate($rows[$source]));
            $used = $this->activeApplications($clinic, $this->rows('invoice_credit_applications', ['clinic_id' => $clinic, 'correction_id' => $correctionId], true), true);
            if ($base > $sourceState['position']['refundable_base_cents']) { throw new \DomainException('Incoming credit funding must be explicitly returned before onward application.'); }
            if ($base > $sourceState['position']['patient_credit_base_cents'] || $base > $targetPosition['remaining_base_cents'] || $amount > InvoiceCorrectionMoney::cents($correction['amount_original']) - $this->sumRows($used, 'amount_original') || $base > InvoiceCorrectionMoney::cents($correction['amount_base']) - $this->sumRows($used, 'amount_base')) { throw new \DomainException('Application exceeds available cash-backed credit or replacement balance.'); }
            $id = $this->insert('invoice_credit_applications', ['clinic_id' => $clinic, 'correction_id' => $correctionId, 'source_finance_id' => $source, 'target_finance_id' => $target, 'patient_id' => $rows[$source]['patient_id'], 'currency' => $rows[$source]['currency'], 'amount_base' => InvoiceCorrectionMoney::decimal($base), 'amount_original' => InvoiceCorrectionMoney::decimal($amount), 'exchange_rate' => $this->rate($rows[$source]), 'idempotency_key' => $key, 'request_hash' => $hash, 'created_by' => $actor, 'created_at' => $this->businessNow($clinic)->format('Y-m-d H:i:s')]);
            return $this->finishCredit($clinic, $actor, $source, $target, $id, $targetPosition,
                $unit, $base);
        });
    }
    /** Immutable reversals affect application availability only from their recorded date. */
    private function returnsByApplication(int $clinic, array $applications, bool $locked = false, ?string $asOf = null): array
    {
        $rows = $this->rows('invoice_credit_application_reversals', [
            'clinic_id'=>$clinic, 'application_id'=>array_column($applications, 'id'),
        ], $locked, $asOf);
        $returns = [];
        foreach ($rows as $row) {
            if (isset($returns[$row['application_id']])) throw new \DomainException('Ambiguous application reversal history.');
            $returns[$row['application_id']] = [$row];
        }
        return $returns;
    }
    private function activeApplications(int $clinic, array $applications, bool $locked = false, ?string $asOf = null): array
    {
        $returned = $this->returnsByApplication($clinic, $applications, $locked, $asOf);
        return array_values(array_filter($applications, static fn($row) => !isset($returned[$row['id']])));
    }
    public function reverseApplication(int $clinic, int $applicationId, int $actor, array $input): array
    {
        $this->assertEnabled(); $this->authorize($clinic, $actor, 'edit'); $this->authorize($clinic, $actor, 'create');
        $key = $input['idempotency_key'] ?? ''; $reason = $input['reason'] ?? '';
        if (!is_string($key) || !preg_match('/^[A-Za-z0-9._:-]{16,100}$/D', $key) || !is_string($reason) || !preg_match('//u', $reason) || trim($reason) === '' || mb_strlen($reason) > 2000) { throw new \DomainException('Explicit return reason and request identity required.'); }
        $application = $this->rows('invoice_credit_applications', ['clinic_id' => $clinic, 'id' => $applicationId])[0] ?? null;
        if (!$application) { throw new \DomainException('Application not found in clinic.'); }
        $source = (int) $application['source_finance_id']; $target = (int) $application['target_finance_id'];
        $hash = $this->hash(['application_id' => $applicationId, 'reason' => trim($reason), 'idempotency_key' => $key]);
        return $this->transaction(function () use ($clinic, $source, $target, $actor, $key, $reason, $hash, $applicationId) {
            $this->lockInvoices($clinic, [$source, $target]); $this->authorize($clinic, $actor, 'edit'); $this->authorize($clinic, $actor, 'create');
            $existing = $this->rows('invoice_credit_application_reversals', ['clinic_id' => $clinic, 'idempotency_key' => $key], true)[0] ?? null;
            if ($existing) { if (!hash_equals($existing['request_hash'], $hash)) { throw new \DomainException('Return request identity conflict.'); } return $existing + ['idempotent' => true]; }
            $this->assertReminderIdle($clinic, [$source, $target]);
            $application = $this->rows('invoice_credit_applications', ['clinic_id' => $clinic, 'id' => $applicationId], true)[0] ?? null;
            if (!$application || !$this->activeApplications($clinic, [$application], true)) { throw new \DomainException('Application already returned or unavailable.'); }
            $amount = InvoiceCorrectionMoney::cents($application['amount_base']);
            $targetPosition = $this->position($clinic, $target, true);
            if ($amount > $targetPosition['incoming_base_cents']) { throw new \DomainException('Application funding is unavailable for explicit return.'); }
            // Full return reopens target AR; never changes clinical records or creates cash.
            $id = $this->insert('invoice_credit_application_reversals', ['clinic_id' => $clinic, 'application_id' => $applicationId, 'reason' => trim($reason), 'idempotency_key' => $key, 'request_hash' => $hash, 'created_by' => $actor, 'created_at' => $this->businessNow($clinic)->format('Y-m-d H:i:s')]);
            // Recovery must work after a currency change. Only label amounts when both bookings agree.
            $booking = (new FinanceBookedCurrency($this->db))->document($clinic, 'f.id', 'f.created_at');
            $units = array_column($this->db->table('finances f')->select($booking . ' AS unit', false)
                ->where('f.clinic_id', $clinic)->whereIn('f.id', [$source, $target])->get()->getResultArray(), 'unit');
            $unit = count($units) === 2 && $units[0] === $units[1] ? $units[0] : null;
            return $this->finishCredit($clinic, $actor, $source, $target, $id, $targetPosition,
                $unit, $amount, $applicationId, $reason);
        });
    }
}
