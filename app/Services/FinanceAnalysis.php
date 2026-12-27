<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/** Shared by the finance overview and the detailed report after their respective access checks. */
final class FinanceAnalysis
{
    public function __construct(private BaseConnection $db) {}

    public function read(int $clinicId, string $startDate, string $endDate): array
    {
        $reader = new FinanceCashReadService($this->db, $clinicId);
        $ledger = $reader->ledger($clinicId, $startDate, $endDate);
        $obligations = new FinanceObligationReadService($this->db);
        $arAgingSummary = $obligations->summary($clinicId, $endDate, true, $startDate);
        $apAgingSummary = $obligations->summary($clinicId, $endDate, false);
        $providerPayoutStats = (new \App\Models\ProviderPayoutModel($this->db))->getClosingBalancesByClinic($clinicId, $endDate);
        $moneyIn = $ledger['summary']['net_received'];
        $moneyOut = $ledger['summary']['net_paid'];
        $baseCurrency = $ledger['reporting_currency'];
        // Aging uses the settings service. Withhold combined figures if its unit differs from this ledger.
        $sameUnit = $baseCurrency !== 'UNKNOWN'
            && $baseCurrency === ProviderCurrencySummary::currency(settings()->get('currency', ''));
        $customersOweUs = $sameUnit ? $arAgingSummary['total_balance_due'] : null;
        $expensePayables = $sameUnit ? $apAgingSummary['total_balance_due'] : null;
        $providerCompatible = $sameUnit && ProviderCurrencySummary::baseCompatible($providerPayoutStats, $baseCurrency);
        $providerPayables = $providerCompatible ? $providerPayoutStats['total_provider_balance'] : null;
        $weOweOthers = $providerPayables !== null && $expensePayables !== null ? $expensePayables + $providerPayables : null;
        $clinicOwesByCurrency = null;
        if ($expensePayables !== null && empty($providerPayoutStats['unknown_count'])) {
            $clinicOwesByCurrency = [$baseCurrency => $expensePayables];
            foreach ($providerPayoutStats['currency_buckets'] as $currency => $bucket) {
                $clinicOwesByCurrency[$currency] = ($clinicOwesByCurrency[$currency] ?? 0)
                    + $bucket['total_provider_balance'];
            }
        }
        return [
            'ledger'=>$ledger, 'stats'=>self::summarize($ledger['rows'], $ledger['summary']['undated_expense_cash']),
            'receivable'=>$arAgingSummary, 'payable'=>$apAgingSummary,
            'treasury_closing'=>$reader->closingBalances($clinicId, $endDate),
            'owner_summary' => [
                'billed' => $sameUnit ? $arAgingSummary['billed'] : null,
                'money_in' => $moneyIn === null ? null : round($moneyIn, 2),
                'money_out' => $moneyOut === null ? null : round($moneyOut, 2),
                'customers_owe_us' => $customersOweUs,
                'we_owe_others' => $weOweOthers !== null ? round($weOweOthers, 2) : null,
                'clinic_owes_by_currency' => $clinicOwesByCurrency,
                'expense_payables' => $expensePayables,
                'provider_currency_summary' => $providerPayoutStats,
                'provider_payables' => $providerPayables !== null ? round($providerPayables, 2) : null,
                'as_of_date' => $endDate,
            ],
        ];
    }

    public static function summarize(array $rows, bool $undated = false): array
    {
        $stats = [
            'gross_collections' => 0.0,
            'refunds_total' => 0.0,
            'voided_receipts' => 0.0,
            'expenses_paid' => 0.0,
            'supplier_refunds' => 0.0,
            'provider_paid_cash_total' => 0.0,
            'net_clinic_cash' => 0.0,
            'safe_cash_in' => 0.0,
            'safe_cash_out' => 0.0,
            'safe_cash_net' => 0.0,
            'total_transactions' => 0,
            'average_transaction' => 0.0,
            'transaction_summary' => [],
        ];

        $unknown = false;
        $summary = [];
        $externalTransactionsCount = 0;
        $absoluteExternalCash = 0.0;

        foreach ($rows as $row) {
            $type = (string) ($row['event_type'] ?? '');
            $source = (string) ($row['event_source'] ?? '');
            $amountBase = floatval($row['amount_base'] ?? 0);
            $signedAmount = floatval($row['signed_amount_base'] ?? 0);
            $liquidityAccount = (string) ($row['liquidity_account'] ?? '');
            $paymentMethod = strtolower((string) ($row['payment_method'] ?? ''));

            // Exclude nonexternal rows: transfers and noncash adjustments
            if ($source === 'liquidity_transfer' || in_array($type, ['transfer_in', 'transfer_out', 'adjustment'], true)) {
                continue;
            }

            if ($row['amount_base'] === null && $source !== 'provider_payout_payment') $unknown = true;
            $externalTransactionsCount++;
            $absoluteExternalCash += abs($signedAmount);

            if ($type === 'payment') {
                $stats['gross_collections'] += $amountBase;
            } elseif ($type === 'void') {
                $stats['voided_receipts'] += $amountBase;
            } elseif ($type === 'refund') {
                $stats['refunds_total'] += $amountBase;
            } elseif ($type === 'expense') {
                $stats['expenses_paid'] += $amountBase;
            } elseif (in_array($type, ['vendor_refund', 'supplier_refund'], true)) {
                $stats['expenses_paid'] -= $amountBase;
                if (empty($row['is_void'])) $stats['supplier_refunds'] += $amountBase;
            } elseif ($source === 'provider_payout_payment') {
                $stats['provider_paid_cash_total'] += $type === 'providerRepayment' ? -$amountBase : $amountBase;
            }

            // Preserve the legacy cash fallback only when no account was recorded.
            $isSafeCash = $liquidityAccount === 'safe_cash' || ($liquidityAccount === '' && $paymentMethod === 'cash');
            if ($isSafeCash) {
                if ($signedAmount > 0) {
                    $stats['safe_cash_in'] += $signedAmount;
                } elseif ($signedAmount < 0) {
                    $stats['safe_cash_out'] += abs($signedAmount);
                }
            }

            $summary[$type] ??= ['transaction_type'=>$type, 'count'=>0, 'total_amount'=>0.0];
            $summary[$type]['count']++;
            $summary[$type]['total_amount'] += abs($signedAmount);
        }

        ksort($summary, SORT_STRING);
        foreach ($summary as &$row) {
            $row['total_amount'] = round($row['total_amount'], 2);
            $row['average_amount'] = $row['count'] > 0 ? round($row['total_amount'] / $row['count'], 2) : 0.0;
        }
        unset($row);

        foreach ($stats as $key=>$value) {
            if (is_float($value)) $stats[$key] = round($value, 2);
        }
        $stats['total_transactions'] = $externalTransactionsCount;
        $stats['safe_cash_net'] = round($stats['safe_cash_in'] - $stats['safe_cash_out'], 2);
        $stats['net_clinic_cash'] = round(
            $stats['gross_collections'] - $stats['voided_receipts'] - $stats['refunds_total'] - $stats['expenses_paid'] - $stats['provider_paid_cash_total'],
            2
        );
        $stats['average_transaction'] = $stats['total_transactions'] > 0
            ? round($absoluteExternalCash / $stats['total_transactions'], 2)
            : 0.0;
        $stats['transaction_summary'] = array_values($summary);

        [$nativeCash, $unconverted] = ProviderCurrencySummary::cash($rows);
        $stats['provider_cash_summary'] = $nativeCash;
        $stats['provider_currency_unavailable'] = (bool) $unconverted;
        if ($unconverted) $stats['provider_paid_cash_total'] = null;
        if ($undated || $unknown) $stats['expenses_paid'] = null;
        if ($unknown) $stats['gross_collections'] = $stats['voided_receipts'] = $stats['refunds_total'] = $stats['supplier_refunds'] = null;
        if ($unknown || $unconverted || $undated) {
            foreach (['net_clinic_cash','safe_cash_in','safe_cash_out','safe_cash_net','average_transaction'] as $key) {
                $stats[$key] = null;
            }
            $stats['transaction_summary'] = [];
        }
        return $stats;
    }
}
