<?php

namespace App\Services;

use App\Services\InvoiceCorrectionMoney as Money;
use CodeIgniter\Database\BaseConnection;

/** Linked receipt balances are evidence of allocation, never authority to spend a patient advance. */
final class StandaloneReceiptProjection
{
    public function __construct(private BaseConnection $db) {}

    public function withBalances(array $rows, int $clinic): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (($row['transaction_type'] ?? '') === 'payment' && !empty($row['patient_id'])
                && (int) ($row['clinic_id'] ?? $clinic) === $clinic) {
                $ids[] = (int) $row['id'];
            }
        }
        if ($clinic <= 0 || !$ids || !$this->db->tableExists(ReceiptAllocation::TABLE)) {
            return $rows;
        }

        $history = [];
        foreach (array_chunk($ids, 500) as $batch) {
            $links = $this->db->table(ReceiptAllocation::TABLE)
                ->select('receipt_id, invoice_id, operation, amount_base, currency')
                ->where('clinic_id', $clinic)->whereIn('receipt_id', $batch)
                ->orderBy('id')->get()->getResultArray();
            foreach ($links as $link) {
                $history[$link['receipt_id']][] = $link;
            }
        }
        foreach ($rows as $key => $row) {
            if (isset($history[$row['id']]) && (int) ($row['clinic_id'] ?? $clinic) === $clinic
                && $row['transaction_type'] === 'payment') {
                $rows[$key]['standalone_receipt'] = self::position($row, $history[$row['id']]);
            }
        }
        return $rows;
    }

    /** Unlinked historical receipts have no established allocation policy. */
    public static function position(array $row, array $links): ?array
    {
        if (!$links) return null;
        $unknown = ['currency'=>null, 'original_base'=>null, 'void_base'=>null, 'refund_base'=>null,
            'net_base'=>null, 'allocated_base'=>null, 'available_base'=>null, 'refundable_base'=>null];
        try {
            $total = Money::nonNegative($row['total_amount'] ?? null);
            $unit = $row['currency'] ?? null;
            if (!$total || ProviderCurrencySummary::currency($unit) === 'UNKNOWN'
                || (array_key_exists('booked_currency', $row) && $row['booked_currency'] !== $unit)) {
                return $unknown;
            }
            foreach ($links as $link) {
                if ($link['currency'] !== $unit || (int) $link['receipt_id'] !== (int) $row['id']
                    || !in_array($link['operation'], ['apply', 'move', 'release', 'refund', 'void'], true)) {
                    return $unknown;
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
            ];
        } catch (\DomainException) {
            return $unknown;
        }
    }
}
