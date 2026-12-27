<?php

namespace App\Services;

use App\Services\InvoiceCorrectionMoney as Money;
use CodeIgniter\Database\BaseConnection;

/** Linked receipt balances are evidence of allocation, never authority to spend a patient advance. */
final class StandaloneReceiptProjection
{
    public function __construct(private BaseConnection $db) {}

    private static function receiptIds(array $rows, int $clinic): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (($row['transaction_type'] ?? '') === 'payment' && !empty($row['patient_id'])
                && (int) ($row['clinic_id'] ?? $clinic) === $clinic) {
                $ids[] = (int) $row['id'];
            }
        }
        return $clinic > 0 ? $ids : [];
    }

    /** Complete child history for both the balance and correction checks on a ledger page. */
    public function ledgerPayments(array $rows, int $clinic): array
    {
        $payments = [];
        foreach (array_chunk(self::receiptIds($rows, $clinic), 500) as $ids) {
            $unit = (new FinanceBookedCurrency($this->db))->receipt($clinic, 'finance_payments');
            foreach ($this->db->table('finance_payments')->select('finance_payments.*')
                ->select($unit . ' AS booked_unit', false)->where('clinic_id', $clinic)
                ->whereIn('finance_id', $ids)->get()->getResultArray() as $payment) {
                $payments[$payment['finance_id']][] = $payment;
            }
        }
        return $payments;
    }

    /** Only pass complete clinic-scoped child history, never the day's cash events. */
    public function withBalances(array $rows, int $clinic, ?array $paymentsByFinance = null, bool $ledger = false): array
    {
        $ids = self::receiptIds($rows, $clinic);
        if (!$ids) {
            return $rows;
        }

        $history = [];
        if ($this->db->tableExists(ReceiptAllocation::TABLE)) {
            foreach (array_chunk($ids, 500) as $batch) {
                $links = $this->db->table(ReceiptAllocation::TABLE)
                    ->select('clinic_id, receipt_id, invoice_id, operation, amount_base, currency, void_payment_id, business_date')
                    ->where('clinic_id', $clinic)->whereIn('receipt_id', $batch)
                    ->orderBy('id')->get()->getResultArray();
                foreach ($links as $link) {
                    $history[$link['receipt_id']][] = $link;
                }
            }
        }
        $paymentsByFinance ??= $this->db->tableExists('finance_payments') ? $this->ledgerPayments($rows, $clinic) : [];
        foreach ($rows as $key => $row) {
            $rid = (int) ($row['id'] ?? 0);
            if ((int) ($row['clinic_id'] ?? $clinic) !== $clinic || ($row['transaction_type'] ?? '') !== 'payment') {
                continue;
            }
            $rows[$key] = self::withHistory($clinic, $row, $history[$rid] ?? [], $paymentsByFinance[$rid] ?? [], $ledger);
        }
        return $rows;
    }

    private const UNKNOWN = ['currency'=>null, 'original_base'=>null, 'void_base'=>null, 'refund_base'=>null,
        'net_base'=>null, 'allocated_base'=>null, 'available_base'=>null, 'refundable_base'=>null];

    /** Require the exact child events before deriving balances from a receipt's links. */
    public static function withHistory(int $clinic, array $row, array $links, array $payments, bool $ledger = false): array
    {
        unset($row['standalone_receipt'], $row['standalone_receipt_ambiguous']);
        if ($links) {
            if (ReceiptAllocation::verifyReceiptPayments($clinic, (int) $row['id'], (string) ($row['currency'] ?? ''), $payments, $links)) {
                $row['standalone_receipt'] = self::position($row, $links, $ledger);
            } else {
                $row['standalone_receipt'] = self::UNKNOWN;
                $row['standalone_receipt_ambiguous'] = true;
            }
        } elseif (self::hasUnlinkedReversal([], $payments)) {
            $row['standalone_receipt_ambiguous'] = true;
        }
        return $row;
    }

    /** At least one verified destination must differ from a currently funded source. */
    public static function canMove(array $sources, array $targetsById): bool
    {
        return $sources && $targetsById && (count($sources) > 1 || count($targetsById) > 1
            || (int)reset($sources) !== (int)array_key_first($targetsById));
    }

    /** Unlinked historical receipts have no established allocation policy. */
    public static function position(array $row, array $links, bool $ledger = false): ?array
    {
        if (!$links) return null;
        try {
            $total = Money::nonNegative($row['total_amount'] ?? null);
            $unit = $row['currency'] ?? null;
            if (!$total || ProviderCurrencySummary::currency($unit) === 'UNKNOWN'
                || (array_key_exists('booked_currency', $row) && $row['booked_currency'] !== $unit)) {
                return self::UNKNOWN;
            }
            foreach ($links as $link) {
                if ($link['currency'] !== $unit || (int) $link['receipt_id'] !== (int) $row['id']
                    || !in_array($link['operation'], ['apply', 'move', 'release', 'refund', 'void'], true)) {
                    return self::UNKNOWN;
                }
            }
            $state = ReceiptAllocation::funds($total, $links);
            $void = $state['void'] ? $total : 0;
            $refund = $state['refunded'];
            $net = $state['net'];
            return [
                'currency' => $unit,
                'original_base' => Money::decimal($total),
                'void_base' => Money::decimal($void),
                'refund_base' => Money::decimal($refund),
                'net_base' => Money::decimal($net),
                'allocated_base' => Money::decimal($net - $state['free']),
                'available_base' => Money::decimal($state['free']),
                'refundable_base' => Money::decimal($state['refundable']),
            ] + ($ledger ? ['allocated_invoices'=>array_keys(array_filter($state['linked']))] : []);
        } catch (\DomainException) {
            return self::UNKNOWN;
        }
    }

    /** Detail already has the document rows, even when correction writes are paused. */
    public static function hasUnlinkedReversal(array $panel, array $payments): bool
    {
        if (!empty($panel['history'])) {
            return false;
        }
        foreach ($payments as $payment) {
            if (in_array($payment['type'] ?? null, ['refund', 'void', '', null], true)) {
                return true;
            }
        }
        return false;
    }

    /** Single canonical effective payment status and 2-decimal breakdown for standalone receipts. */
    public static function status(array $row, ?string $baseCurrency = null, bool $hasReversalLink = false): array
    {
        $rawStatus = strtolower(trim((string) ($row['payment_status'] ?? '')));
        $rawLabelKey = $rawStatus !== '' ? 'Finance.' . $rawStatus : 'UI.patientNa';
        $passthrough = [
            'key' => $rawStatus,
            'label_key' => $rawLabelKey,
            'effective' => false,
            'unknown' => false,
            'currency' => null,
            'original_base' => null,
            'void_base' => null,
            'refund_base' => null,
            'net_base' => null,
        ];
        if (strtolower(trim((string) ($row['transaction_type'] ?? ''))) !== 'payment') {
            return $passthrough;
        }
        $sr = array_key_exists('standalone_receipt', $row) ? $row['standalone_receipt'] : null;
        if ($sr === null) {
            if ($hasReversalLink || !empty($row['standalone_receipt_ambiguous'])) {
                return [
                    'key' => 'unknown',
                    'label_key' => 'Finance.historicalBalanceUnavailable',
                    'effective' => true,
                    'unknown' => true,
                    'currency' => null,
                    'original_base' => null,
                    'void_base' => null,
                    'refund_base' => null,
                    'net_base' => null,
                ];
            }
            return $passthrough;
        }
        $unknown = [
            'key' => 'unknown',
            'label_key' => 'Finance.historicalBalanceUnavailable',
            'effective' => true,
            'unknown' => true,
            'currency' => null,
            'original_base' => null,
            'void_base' => null,
            'refund_base' => null,
            'net_base' => null,
        ];
        if (!is_array($sr)) {
            return $unknown;
        }
        try {
            $unit = ProviderCurrencySummary::currency($sr['currency'] ?? null);
            $expectedUnit = ProviderCurrencySummary::currency($baseCurrency ?? ($row['booked_currency'] ?? null));
            if ($unit === 'UNKNOWN' || ($expectedUnit !== 'UNKNOWN' && $unit !== $expectedUnit)) {
                return $unknown;
            }
            if (array_key_exists('total_amount', $row) && $row['total_amount'] !== null && $row['total_amount'] !== '') {
                $rowTotal = Money::nonNegative($row['total_amount']);
            } elseif (isset($row['amount']) && is_numeric($row['amount'])) {
                $rowTotal = Money::nonNegative((float) $row['amount'] - (float) ($row['discount_amount'] ?? 0) + (float) ($row['tax_amount'] ?? 0));
            } else {
                return $unknown;
            }
            $orig = array_key_exists('original_base', $sr) ? Money::nonNegative($sr['original_base']) : $rowTotal;
            if ($orig !== $rowTotal || $orig <= 0 || !array_key_exists('net_base', $sr) || $sr['net_base'] === null || $sr['net_base'] === '') {
                return $unknown;
            }
            $net = Money::nonNegative($sr['net_base']);
            $void = array_key_exists('void_base', $sr) ? Money::nonNegative($sr['void_base']) : 0;
            $refund = array_key_exists('refund_base', $sr) ? Money::nonNegative($sr['refund_base']) : 0;
            $allocated = array_key_exists('allocated_base', $sr) ? Money::nonNegative($sr['allocated_base']) : null;
            $available = array_key_exists('available_base', $sr) ? Money::nonNegative($sr['available_base']) : null;
            $amounts = [
                'currency' => $unit,
                'original_base' => Money::decimal($orig),
                'void_base' => Money::decimal($void),
                'refund_base' => Money::decimal($refund),
                'net_base' => Money::decimal($net),
            ];
            if ($void > 0) {
                if ($void !== $orig || $net !== 0 || $refund !== 0
                    || ($allocated !== null && $allocated !== 0)
                    || ($available !== null && $available !== 0)) {
                    return $unknown;
                }
                return ['key' => 'void', 'label_key' => 'ReceiptLink.voided', 'effective' => true, 'unknown' => false] + $amounts;
            }
            if ($refund > 0) {
                if ($refund + $net !== $orig) {
                    return $unknown;
                }
                if ($refund === $orig && $net === 0) {
                    return ['key' => 'refunded', 'label_key' => 'ReceiptLink.fullyRefunded', 'effective' => true, 'unknown' => false] + $amounts;
                }
                return ['key' => 'partially_refunded', 'label_key' => 'ReceiptLink.partiallyRefunded', 'effective' => true, 'unknown' => false] + $amounts;
            }
            if ($net !== $orig) {
                return $unknown;
            }
            return ['key' => $rawStatus, 'label_key' => $rawLabelKey, 'effective' => false, 'unknown' => false] + $amounts;
        } catch (\DomainException) {
            return $unknown;
        }
    }
}
