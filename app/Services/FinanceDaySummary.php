<?php

namespace App\Services;

/** Read-only projection of one clinic day's canonical ledger. All amounts here are integer cents. */
final class FinanceDaySummary
{
    public const SOURCE_LIMIT = 1000;
    private const PAGE_SIZE = 100;

    public static function project(array $ledger, string $day, int $page = 0, int $drawer = 0): array
    {
        $unit = ProviderCurrencySummary::currency($ledger['reporting_currency']);
        $totals = array_fill_keys([
            'gross', 'corrections', 'refunds', 'earlier', 'supplier', 'supplierCorrections', 'supplierEarlier',
            'providerReturns', 'other', 'otherRefunds', 'outgoings', 'transfersIn', 'transfersOut',
        ], $unit === 'UNKNOWN' ? null : 0);
        $cash = array_fill_keys(['cashIn', 'cashOut', 'cashTransfers', 'cashCorrections'], 0);
        $treasury = new FinanceTreasuryService();
        $undated = $ledger['summary']['undated_expense_accounts'];
        $cashGap = in_array('safe_cash', $undated, true) || array_diff($undated, FinanceTreasuryService::ACCOUNTS);
        if ($undated) {
            $totals['outgoings'] = null;
        }
        $rows = [];
        $voidedFinanceIds = [];
        $excluded = $earlier = 0;
        foreach ($ledger['rows'] as $event) {
            $type = $event['event_type'];
            if ($type === 'adjustment') {
                continue;
            }
            $group = self::group($event, $day);
            if ($group === 'corrections'
                || ($type === 'void' && ($event['event_source'] ?? '') !== 'expense_settlement')) {
                if (!empty($event['finance_id'])) {
                    $voidedFinanceIds[(int) $event['finance_id']] = true;
                }
                if (($event['event_source'] ?? '') === 'direct_transaction' && !empty($event['original_id'])) {
                    $voidedFinanceIds[(int) $event['original_id']] = true;
                }
            }
            $amount = self::amount($event, $unit);
            if ($group === 'unlinked') {
                // Neither today's net nor the original day can be established from an orphan void.
                $totals['corrections'] = $totals['earlier'] = null;
            } elseif ($group === 'earlier' || $group === 'supplierEarlier') {
                ++$earlier;
            }
            if ($group === 'supplierUnlinked') {
                $totals['supplierCorrections'] = null;
            }
            if (array_key_exists($group, $totals)) {
                $totals[$group] = $amount === null || $totals[$group] === null
                    ? null : $totals[$group] + abs($amount);
            }
            $movement = self::drawerMovement($event, $group, $amount, $unit, $treasury);
            $review = $amount === null || $movement === null || $event['currency'] === 'UNKNOWN';
            if ($review) {
                ++$excluded;
            }
            // Only the count is personal. The report and movement list remain clinic-wide.
            $operator = (int)($event['operator'] ?? 0);
            if ($movement === null || ($movement !== 0 && $drawer && $operator < 1)) {
                $cashGap = true;
            } elseif ($movement !== 0 && (!$drawer || $operator === $drawer)) {
                $bucket = match ($type) {
                    'void' => 'cashCorrections',
                    'transfer_in', 'transfer_out' => 'cashTransfers',
                    default => $movement > 0 ? 'cashIn' : 'cashOut',
                };
                $cash[$bucket] += $movement;
            }
            $rows[] = compact('group', 'amount', 'movement', 'review') + array_intersect_key($event, array_flip([
                'id', 'reference', 'finance_id', 'provider_payout_id', 'payment_method', 'liquidity_account', 'patient_label',
                'original_id', 'original_date', 'event_source', 'currency', 'amount_original',
            ]));
        }

        $totals['net'] = isset($totals['gross'], $totals['corrections'], $totals['refunds'])
            ? $totals['gross'] - $totals['corrections'] - $totals['refunds'] : null;
        $count = count($rows);
        $pages = max(1, (int) ceil($count / self::PAGE_SIZE));
        $showRows = $page > 0;
        $page = min($pages, max(1, $page));
        $rows = array_slice($rows, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        return compact('totals', 'rows', 'page', 'pages', 'count', 'earlier', 'excluded') + [
            'voided_finance_ids' => $voidedFinanceIds,
            'drawer' => $drawer,
            'cash' => $cashGap || $unit === 'UNKNOWN' ? null : $cash,
            'undated' => (bool) $undated,
            'showRows' => $showRows,
        ];
    }

    /** Project every visible gross receipt, including those already excluded from correction. */
    public static function visibleDirectFinanceIds(array $day): array
    {
        $ids = [];
        foreach ($day['rows'] ?? [] as $row) {
            if (($row['event_source'] ?? '') === 'direct_transaction'
                && ($row['group'] ?? '') === 'gross'
                && !empty($row['finance_id'])) {
                $ids[] = (int) $row['finance_id'];
            }
        }
        return array_values(array_unique($ids));
    }

    /** Apply batched clinic-scoped StandaloneReceiptProjection status onto visible page results. */
    public static function withAuthoritativeVoidStatus(array $day, array $projectedRecords, array $advisoryRestrictions = []): array
    {
        $visibleIds = self::visibleDirectFinanceIds($day);
        if ($visibleIds === []) {
            return $day;
        }
        $byId = [];
        foreach ($projectedRecords as $record) {
            if (!empty($record['id'])) {
                $byId[(int) $record['id']] = $record;
            }
        }
        $voided = is_array($day['voided_finance_ids'] ?? null) ? $day['voided_finance_ids'] : [];
        $receiptStatuses = is_array($day['receipt_statuses'] ?? null) ? $day['receipt_statuses'] : [];
        foreach ($visibleIds as $id) {
            $rec = $byId[$id] ?? null;
            $sr = $rec['standalone_receipt'] ?? null;
            $exhausted = is_array($sr) && (
                ($sr['net_base'] ?? null) === null
                || ($sr['net_base'] ?? null) === '0.00'
                || (!empty($sr['original_base'])
                    && (($sr['void_base'] ?? null) === $sr['original_base']
                        || ($sr['refund_base'] ?? null) === $sr['original_base']))
            );
            if (!$rec
                || ($rec['transaction_type'] ?? '') !== 'payment'
                || ($rec['payment_status'] ?? '') !== 'paid'
                || empty($rec['patient_id'])
                || !empty($rec['examination_id'])
                || !empty($rec['source_entity_type'])
                || !empty($rec['standalone_receipt_ambiguous'])
                || !empty($advisoryRestrictions[$id])
                || $exhausted) {
                $voided[$id] = true;
            }
            $receiptStatuses[$id] = $rec
                ? StandaloneReceiptProjection::status($rec, $rec['booked_currency'] ?? ($rec['currency'] ?? null))
                : [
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
        $day['voided_finance_ids'] = $voided;
        $day['receipt_statuses'] = $receiptStatuses;
        return $day;
    }

    private static function group(array $event, string $day): string
    {
        $patient = ($event['patient_id'] ?? 0) > 0 || $event['event_source'] === 'invoice_settlement';
        if ($event['event_type'] === 'void') {
            $supplier = $event['event_source'] === 'expense_settlement';
            $date = $event['original_date'] ?? '';
            if (empty($event['original_id']) || $date > $day
                || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                return $supplier ? 'supplierUnlinked' : 'unlinked';
            }
            if ($date < $day) {
                return $supplier ? 'supplierEarlier' : 'earlier';
            }
            return $supplier ? 'supplierCorrections' : 'corrections';
        }
        return match ($event['event_type']) {
            'payment' => $patient ? 'gross' : 'other',
            'refund' => $patient ? 'refunds' : 'otherRefunds',
            'providerRepayment' => 'providerReturns',
            'vendor_refund' => 'supplier',
            'transfer_in' => 'transfersIn',
            'transfer_out' => 'transfersOut',
            'expense', 'provider_payout_payment' => 'outgoings',
        };
    }

    private static function amount(array $event, string $unit): ?int
    {
        if ($unit === 'UNKNOWN' || $event['base_currency'] !== $unit) {
            return null;
        }
        try {
            $amount = InvoiceCorrectionMoney::cents($event['signed_amount_base']);
        } catch (\DomainException) {
            return null;
        }
        $incoming = in_array($event['event_type'], ['payment', 'transfer_in', 'vendor_refund', 'providerRepayment'], true)
            || ($event['event_type'] === 'void' && $event['event_source'] === 'expense_settlement');
        return ($incoming ? $amount > 0 : $amount < 0) ? $amount : null;
    }

    /** A prior-day correction changes earlier records, never the notes counted today. */
    private static function drawerMovement(array $event, string $group, ?int $amount, string $unit,
        FinanceTreasuryService $treasury): ?int
    {
        if (in_array($group, ['earlier', 'supplierEarlier'], true)) {
            return 0;
        }
        $account = $event['liquidity_account'];
        if ($event['event_source'] === 'liquidity_transfer') {
            if (!$treasury->isValidLiquidityAccount($account)) {
                return null;
            }
            return $account === 'safe_cash' ? $amount : 0;
        }
        $method = strtolower(trim((string) $event['payment_method']));
        if ($event['event_type'] === 'void' && (in_array($group, ['unlinked', 'supplierUnlinked'], true)
            || ($event['original_method'] ?? null) !== $event['payment_method'] || ($event['original_account'] ?? null) !== $account)) {
            return null;
        }
        // Expense method and funding source are independent. Only safe-funded outflows affect this drawer.
        if ($event['event_type'] === 'expense') {
            if (!$treasury->isValidLiquidityAccount($account)) return null;
            if ($account !== 'safe_cash') return 0;
        } elseif (!$account || !$treasury->isCompatibleLiquidityAccount($method, $event['external_direction'] ?? '', $account)) {
            return null;
        }
        if ($method !== 'cash' && $event['event_type'] !== 'expense') {
            return 0;
        }
        if ($event['currency'] !== $unit || ($event['exchange_rate'] !== null && (float) $event['exchange_rate'] !== 1.0)) {
            return null;
        }
        try {
            if ($event['amount_original'] !== null && InvoiceCorrectionMoney::cents($event['amount_original']) !== abs($amount ?? 0)) {
                return null;
            }
        } catch (\DomainException) {
            return null;
        }
        return $amount;
    }
}
