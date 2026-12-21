<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/** Read-only balances at posting. A payment date can be backdated and is never an ordering key. */
final class InvoiceReceiptHistory
{
    public function __construct(private BaseConnection $db)
    {
    }

    /** @return array<int,string> Exact due in the verified booked unit, keyed by receipt ID. */
    public function balances(int $clinic, array $invoice, array $rows, string $unit): array
    {
        $id = (int) ($invoice['id'] ?? 0);
        if (!$rows || $id < 1 || $clinic < 1 || $clinic !== (int) ($invoice['clinic_id'] ?? 0)
            || ($invoice['transaction_type'] ?? '') !== 'invoice' || ($invoice['payment_status'] ?? '') === 'cancelled'
            || ProviderCurrencySummary::currency($unit) === 'UNKNOWN') {
            return [];
        }

        try {
            // A correction or credit application has its own posting order. Do not reconstruct
            // that order from payment dates, the current balance or a historical cutoff.
            $corrections = new InvoiceCorrectionService($this->db);
            if ($corrections->supportsSchema()
                ? $corrections->hasEffects($clinic, $id)
                : !$corrections->schemaAbsent()) {
                return [];
            }
            $events = $this->db->table('activity_logs')
                ->select('id, action, user_id, metadata')
                ->where(['clinic_id' => $clinic, 'entity_type' => 'finance', 'entity_id' => $id])
                ->whereIn('action', ['create', 'payment', 'refund', 'void', 'write_off', 'update', 'delete', 'cancel'])
                ->orderBy('id')->get()->getResultArray();
            $confirmed = (new FinanceSettlementRequestService($this->db))->completedReceipts($clinic, $id, $rows);
            return self::project($invoice, $rows, $unit, $events, $confirmed);
        } catch (\Throwable $e) {
            // A receipt still exists when historical proof is unavailable. Never fall back to today's due.
            log_message('warning', 'Receipt balance evidence unavailable for invoice {id}.', ['id' => $id]);
            return [];
        }
    }

    /** Verify the whole chain before returning any historical amount. */
    public static function project(array $invoice, array $rows, string $unit, array $events, array $confirmed): array
    {
        try {
            return self::validatedBalances($invoice, $rows, $unit, $events, $confirmed);
        } catch (\DomainException | \TypeError | \JsonException) {
            return [];
        }
    }

    private static function validatedBalances(array $invoice, array $rows, string $unit, array $events, array $confirmed): array
    {
        if (empty($invoice['id']) || empty($invoice['clinic_id']) || ($invoice['transaction_type'] ?? null) !== 'invoice'
            || ($invoice['payment_status'] ?? 'cancelled') === 'cancelled' || !$rows
            || $unit === 'UNKNOWN' || ProviderCurrencySummary::currency($unit) !== $unit) return [];
        $gross = InvoiceCorrectionMoney::nonNegative($invoice['total_amount'] ?? null);
        $created = false;
        $audit = $updates = [];
        foreach ($events as $event) {
            $data = json_decode($event['metadata'] ?? '', true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($data) || !isset($event['action'])) return [];
            // FinanceMutationService audits the clinician's share against the same parent.
            // Only its complete, distinct shape can be excluded from patient receipt evidence.
            if ($event['action'] === 'payment' && count($data) === 5
                && is_int($data['provider_payout_id'] ?? null) && $data['provider_payout_id'] > 0
                && is_numeric($data['amount'] ?? null) && is_numeric($data['paid_total'] ?? null)
                && is_numeric($data['balance_due'] ?? null) && in_array($data['status'] ?? '', ['partial', 'paid'], true)) {
                continue;
            }
            if ($event['action'] === 'update') {
                if (!$created || !empty($data['receipt_id']) || !self::unchanged($data, $invoice)) return [];
                // Keep an update beside the receipt that actually preceded it, regardless of payment date.
                $updates[array_key_last($audit) ?? 0][] = $data['finance_before'];
                continue;
            }
            if (($data['booked_currency'] ?? null) !== $unit) return [];
            if ($event['action'] === 'create') {
                if ($created || $audit || !empty($data['receipt_id'])) return [];
                $created = true;
                continue;
            }
            $id = $data['receipt_id'] ?? null;
            if (!$created || !(is_string($id) || is_int($id)) || (int) $id < 1 || (string) (int) $id !== (string) $id
                || isset($audit[$id])) return [];
            $audit[$id] = [$event['action'], (int) ($event['user_id'] ?? 0), $data];
        }

        // The supported writers lock the invoice before inserting a receipt and its audit.
        // Require that independent order and complete matching acknowledged or bulk rows.
        if (count($rows) !== count($audit)) return [];
        foreach ($rows as $row) {
            if (!isset($row['id'], $row['clinic_id'], $row['finance_id'], $row['created_by'], $row['type'],
                $row['amount'], $row['payment_method'], $row['payment_date'])) return [];
        }
        usort($rows, static fn($a, $b) => (int) $a['id'] <=> (int) $b['id']);
        if (!$created || array_keys($audit) !== array_map('intval', array_column($rows, 'id'))) return [];
        if (!self::matchesPosition($updates[0] ?? [], 0, $gross)) return [];
        $cash = $adjustments = 0;
        $available = $balances = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            [$action, $actor, $data] = $audit[$id];
            $type = $row['type'];
            $value = InvoiceCorrectionMoney::nonNegative($row['amount']);
            if (!$value || $actor <= 0 || $actor !== (int) $row['created_by']
                || (int) $row['clinic_id'] !== (int) $invoice['clinic_id'] || (int) $row['finance_id'] !== (int) $invoice['id']
                || $unit !== ($row['booked_unit'] ?? null) || $action !== ($type === 'adjustment' ? 'write_off' : $type)) return [];

            $related = $row['related_payment_id'] ?? null;
            if ($type === 'payment' && $related === null) {
                $cash = InvoiceCorrectionMoney::sum($cash, $value);
                $available[$id] = $value;
            } elseif ($type === 'adjustment' && $related === null) {
                $adjustments = InvoiceCorrectionMoney::sum($adjustments, $value);
            } elseif ($type === 'refund' || $type === 'void') {
                if ($related !== null) {
                    if (!isset($available[$related]) || $available[$related] < $value) return [];
                    $available[$related] -= $value;
                } elseif ($type === 'void') {
                    return [];
                }
                $cash = InvoiceCorrectionMoney::sum($cash, -$value);
            } else {
                return [];
            }
            $settled = InvoiceCorrectionMoney::sum($cash, $adjustments);
            if ($cash < 0 || $settled > $gross) return [];
            $position = InvoiceCorrectionPosition::calculate($gross, 0, $cash, $adjustments);
            if (isset($confirmed[$id])) {
                // The acknowledgement is a SELECT * snapshot. Reject omissions even if the
                // remaining JSON has a valid hash. Only skip the read model's joined columns.
                $stored = array_diff_key($row, array_flip(['creator_first_name', 'creator_last_name', 'booked_unit']));
                if (!is_array($confirmed[$id]) || array_diff_key($stored, $confirmed[$id])) return [];
                foreach ($confirmed[$id] as $column => $expected) {
                    if (!(is_scalar($expected) || $expected === null)) return [];
                    if (!array_key_exists($column, $row) || (string) $row[$column] !== (string) $expected
                        || ($row[$column] === null) !== ($expected === null)) return [];
                }
                unset($confirmed[$id]);
            } elseif ($type !== 'payment' || ($data['payment_method'] ?? null) !== $row['payment_method']
                || empty($data['currency']) || $data['currency'] !== ($row['currency'] ?? null)
                || !array_key_exists('liquidity_account', $data) || $data['liquidity_account'] !== ($row['liquidity_account'] ?? null)
                || InvoiceCorrectionMoney::cents($data['amount_original'] ?? null) !== InvoiceCorrectionMoney::cents($row['amount_original'] ?? null)
                || !is_numeric($data['exchange_rate'] ?? null) || (float) $data['exchange_rate'] <= 0
                || (float) $data['exchange_rate'] !== (float) ($row['exchange_rate'] ?? 0)
                || InvoiceCorrectionMoney::cents($data['amount'] ?? null) !== $value
                || InvoiceCorrectionMoney::cents($data['paid_total'] ?? null) !== $settled
                || InvoiceCorrectionMoney::cents($data['balance_due'] ?? null) !== $position['outstanding_cents']) {
                return [];
            }
            if (!self::matchesPosition($updates[$id] ?? [], $settled, $position['outstanding_cents'])) return [];
            $balances[$id] = $position['outstanding'];
        }

        if (!$balances || $confirmed || $settled !== InvoiceCorrectionMoney::nonNegative($invoice['amount_paid'] ?? null)
            || $position['outstanding_cents'] !== InvoiceCorrectionMoney::nonNegative($invoice['original_balance_due'] ?? $invoice['balance_due'] ?? null)
            || $position['outstanding_cents'] !== InvoiceCorrectionMoney::nonNegative($invoice['balance_due'] ?? null)) return [];
        return $balances;
    }

    private static function matchesPosition(array $updates, int $paid, int $due): bool
    {
        foreach ($updates as $row) {
            if (InvoiceCorrectionMoney::nonNegative($row['amount_paid']) !== $paid
                || InvoiceCorrectionMoney::nonNegative($row['balance_due']) !== $due
                || ($due === 0) !== ($row['payment_status'] === 'paid')
                || ($paid === 0 && !in_array($row['payment_status'], ['pending', 'overdue', 'unpaid'], true))) {
                return false;
            }
        }
        return true;
    }

    private static function unchanged(array $data, array $invoice): bool
    {
        foreach (['transaction_type', 'patient_id', 'amount', 'total_amount', 'discount_amount', 'tax_amount',
            'amount_original', 'currency', 'exchange_rate', 'amount_paid', 'balance_due', 'payment_status'] as $key) {
            if (!array_key_exists($key, $data['finance_before'] ?? []) || !array_key_exists($key, $data['finance_after'] ?? [])
                || $data['finance_before'][$key] !== $data['finance_after'][$key]) return false;
            if (in_array($key, ['amount_paid', 'balance_due', 'payment_status'], true)) continue;
            if (!array_key_exists($key, $invoice) || (string) $data['finance_before'][$key] !== (string) $invoice[$key]
                || ($data['finance_before'][$key] === null) !== ($invoice[$key] === null)) return false;
        }
        return true;
    }
}
