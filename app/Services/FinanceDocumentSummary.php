<?php

namespace App\Services;

/** Read-only presentation of recorded amounts. Never infer a unit from the current clinic. */
final class FinanceDocumentSummary
{
    public static function totals(array $rows, string $amount, string $currency): string
    {
        return self::nativeTotals($rows, $amount, $currency)['display'];
    }

    /** Only a single known unit can have a scalar total. */
    public static function nativeTotals(array $rows, string $amount = 'net_production_amount', string $currency = 'currency'): array
    {
        $cents = [];
        $unknown = [];
        foreach ($rows as $row) {
            $unit = ProviderCurrencySummary::currency($row[$currency] ?? null);
            $value = $row[$amount] ?? null;
            if ($unit === 'UNKNOWN' || !is_numeric($value)) {
                // Two missing units are not evidence that the amounts can be added.
                $unknown[] = ProviderCurrencySummary::native(is_numeric($value) ? $value : null, $unit);
                continue;
            }
            $cents[$unit] = ($cents[$unit] ?? 0) + (int) round($value * 100);
        }
        $parts = [];
        foreach ($cents as $unit => $sum) {
            $parts[] = ProviderCurrencySummary::native($sum / 100, $unit);
        }
        return [
            'display' => $rows ? implode(' · ', array_merge($parts, $unknown)) : '—',
            'amount' => !$rows ? 0.0 : (!$unknown && count($cents) === 1 ? reset($cents) / 100.0 : null),
        ];
    }

    public static function receipt(string $type, bool $expense): array
    {
        return match ($type) {
            'adjustment' => ['', 'noncashWriteOff'],
            'payment' => $expense ? ['-', 'expenseSettlement'] : ['+', 'payment'],
            'refund' => $expense ? ['+', 'vendorRefund'] : ['-', 'refund'],
            'void' => [$expense ? '+' : '-', 'void'],
            default => ['', 'unknown'],
        };
    }

    /** Settlement is distinct from dated cash. Never repair the source document here. */
    public static function expense(array $row, array $payments, float $total, string $unit): array
    {
        if (($row['source_entity_type'] ?? '') === 'inventory_usage') {
            return [];
        }
        $gross = (int) round($total * 100);
        $unknown = ['paid'=>null, 'due'=>null, 'rows'=>['paidToDate'=>lang('Finance.unknown'), 'balanceDueLabel'=>lang('Finance.unknown')]];
        $paid = 0;
        foreach ($payments as $payment) {
            $direction = match ($payment['type'] ?? '') {
                'payment', 'adjustment' => 1,
                'refund', 'void' => -1,
                default => 0,
            };
            if (!$direction || !is_numeric($payment['amount'] ?? null) || $payment['amount'] < 0
                || ($payment['booked_unit'] ?? null) !== $unit || ProviderCurrencySummary::currency($unit) === 'UNKNOWN') {
                return $unknown;
            }
            $paid += $direction * (int) round($payment['amount'] * 100);
        }
        if (!$payments) {
            $paid = (int) round(($row['amount_paid'] ?? 0) * 100);
            $due = (int) round(($row['balance_due'] ?? 0) * 100);
            $unpaid = FinanceSettlementService::openWithoutReceipts($row);
            if (($gross > 0 && !$paid && !$unpaid) || ($paid + $due !== $gross && !(!$paid && !$due && $unpaid))) {
                return $unknown;
            }
        }
        if ($paid < 0 || $paid > $gross) {
            return $unknown;
        }
        $rows = [
            'paidToDate'=>ProviderCurrencySummary::native($paid / 100, $unit),
            'balanceDueLabel'=>ProviderCurrencySummary::native(($gross - $paid) / 100, $unit),
        ];
        if (!$payments && $paid > 0) {
            $rows['paidDate'] = !empty($row['paid_date']) ? formatDate($row['paid_date']) : lang('Finance.unknown');
        }
        return ['paid'=>$paid / 100, 'due'=>($gross - $paid) / 100, 'rows'=>$rows];
    }

    public static function settlement(array $finance, array $payments, ?float $cash, ?float $settled, string $unit): array
    {
        $recorded = (float) ($finance['amount_paid'] ?? 0);
        $position = $finance['correction_position'] ?? null;
        // A projected paid status can come entirely from credits.
        $legacy = !$payments && ($recorded > 0 || (!$position && ($finance['payment_status'] ?? '') === 'paid'));
        $verified = !$legacy && ProviderCurrencySummary::currency($unit) !== 'UNKNOWN';
        $adjustments = [];
        foreach ($payments as $payment) {
            if (($payment['booked_unit'] ?? null) !== $unit) {
                $verified = false;
            }
            if ($payment['type'] === 'adjustment') {
                $adjustments[] = $payment;
            }
        }
        $rows = ['netCashReceived' => $verified && $cash !== null
            ? ProviderCurrencySummary::native($cash, $unit) : lang('Finance.unknown')];
        if ($adjustments) {
            $rows['noncashWriteOff'] = self::totals($adjustments, 'amount', 'booked_unit');
        }
        $rows['totalSettled'] = ProviderCurrencySummary::native(
            $position['ledger_settled'] ?? ($verified && $payments && $settled !== null ? $settled : $recorded), $unit
        );
        if ($position) {
            foreach ([
                'invoiceCredits' => 'credited_base',
                'correctedCharge' => 'corrected_charge',
                'creditAppliedHere' => 'incoming_base',
                'creditAppliedElsewhere' => 'outgoing_base',
                'settledAfterTransfers' => 'effective_settlement',
                'remainingPatientCredit' => 'patient_credit_base',
            ] as $label => $key) {
                $rows[$label] = ProviderCurrencySummary::native($position[$key], $unit);
            }
        }
        return $rows;
    }
}
