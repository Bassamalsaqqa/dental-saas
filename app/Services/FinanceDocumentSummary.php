<?php

namespace App\Services;

/** Read-only presentation of recorded amounts. Never infer a unit from the current clinic. */
final class FinanceDocumentSummary
{
    public static function totals(array $rows, string $amount, string $currency): string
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
        return $rows ? implode(' · ', array_merge($parts, $unknown)) : '—';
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
