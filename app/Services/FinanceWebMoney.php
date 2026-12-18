<?php

namespace App\Services;

/** Clinic web input and presentation only. Stored evidence and API scales are independent. */
final class FinanceWebMoney
{
    /** @return array{?float,string,?float,bool} Original amount, unit, rate and display eligibility. */
    public static function original(array $finance, float $total, string $bookedUnit): array
    {
        $booked = ProviderCurrencySummary::currency($bookedUnit);
        $unit = ProviderCurrencySummary::currency($finance['currency'] ?? null);
        $amount = isset($finance['amount_original']) ? (float) $finance['amount_original'] : null;
        $rate = isset($finance['exchange_rate']) ? (float) $finance['exchange_rate'] : null;
        // Legacy rows acquired zero and a unit rate from the migration.
        if ($amount === 0.0 && $rate === 1.0 && $total > 0 && $booked === 'UNKNOWN') {
            $amount = null;
        }
        $visible = $amount !== null && $unit !== 'UNKNOWN'
            && ($unit !== $booked || ($rate !== null && $rate !== 1.0));
        return [$amount, $unit, $rate, $visible];
    }

    public static function valid(mixed $value): bool
    {
        return (is_string($value) || is_int($value) || is_float($value))
            && preg_match('/^(?:[0-9]+(?:\.[0-9]{1,2})?|\.[0-9]{1,2})$/D', (string) $value) === 1;
    }

    public static function amount(mixed $value): string
    {
        return is_numeric($value) ? number_format((float) $value, 2, '.', '') : '';
    }

    public static function rate(mixed $value): string
    {
        $display = self::amount($value);
        return $display === '0.00' && (float) $value > 0 ? lang('Finance.rateBelowCent') : $display;
    }

    public static function historicalRate(mixed $value): string
    {
        return is_numeric($value) && (float) $value > 0 ? self::rate($value) : lang('Finance.unknown');
    }

    public static function precise(mixed $value): bool
    {
        return is_numeric($value) && (float) $value !== round((float) $value, 2);
    }
}
