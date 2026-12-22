<?php

declare(strict_types=1);

namespace App\Services;

final class SupplierBillReview
{
    /** Advisory only. Use the supplier statement's known clinic-currency totals. */
    public static function groups(array $bills): array
    {
        $receipts = $totals = [];
        foreach ($bills as $bill) {
            if (($bill['payment_status'] ?? '') === 'cancelled') {
                continue;
            }
            $scope = (int) $bill['clinic_id'] . '/' . (int) $bill['supplier_id'] . '/';
            $id = (int) $bill['id'];
            $receipt = self::receipt($bill);
            if ($receipt > 0) {
                $receipts[$scope . $receipt][$id] = $bill;
            }

            $date = $bill['transaction_date'] ?? '';
            $gross = (string) ($bill['gross'] ?? '');
            $currency = trim($bill['currency'] ?? '');
            if (($bill['unavailable'] ?? true) || !$date || $date === '0000-00-00' || $currency === ''
                || !preg_match('/^\d+(?:\.\d+)?$/D', $gross) || trim($gross, '0.') === '') {
                continue;
            }
            // Normalize decimal scale without rounding two different totals together.
            $total = str_contains($gross, '.') ? rtrim(rtrim($gross, '0'), '.') : $gross;
            $totals[$scope . $date . '/' . $currency . '/' . $total][$id] = $bill;
        }

        $matches = [];
        foreach ($receipts as $rows) {
            if (count($rows) > 1) {
                $matches[] = ['reason' => 'sameReceipt', 'bills' => $rows];
            }
        }
        foreach ($totals as $rows) {
            if (count($rows) < 2) {
                continue;
            }
            // A repeated receipt already explains this whole group.
            $sources = array_unique(array_map(self::receipt(...), $rows));
            if (count($sources) === 1 && reset($sources) > 0) {
                continue;
            }
            $matches[] = ['reason' => 'sameTotal', 'bills' => $rows];
        }
        return $matches;
    }

    public static function receipt(array $bill): int
    {
        return ($bill['source_entity_type'] ?? '') === 'inventory_receive' ? (int) ($bill['source_entity_id'] ?? 0) : 0;
    }
}
