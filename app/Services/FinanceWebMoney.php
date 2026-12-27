<?php

namespace App\Services;

/** Clinic web input and presentation only. Stored evidence and API scales are independent. */
final class FinanceWebMoney
{
    public const FULL_EXPENSE_ONLY = ['salaries', 'inventory_purchase', 'inventory_cogs'];

    /** Shared by the on-screen and printed document. Never use to settle a bill. */
    public static function documentTerms(array $row): array
    {
        $base = (float)($row['amount'] ?? 0) - (float)($row['discount_amount'] ?? 0);
        $tax = (float)($row['tax_amount'] ?? 0);
        $calculated = round($base + $tax, 2);
        $total = $row['total_amount'] ?? $calculated;
        if (self::conflictsWithLine($row, $calculated)) $total = $calculated;
        $percent = (float)($row['tax_percentage'] ?? 0);
        return [$total, !$percent && $base > 0 ? round($tax / $base * 100, 2) : $percent];
    }

    /** Corroboration for display only. Never convert this discrepancy into a receivable. */
    public static function conflictingInvoiceTotal(array $row): bool
    {
        return self::conflictsWithLine($row, round((float)($row['amount'] ?? 0) - (float)($row['discount_amount'] ?? 0)
            + (float)($row['tax_amount'] ?? 0), 2));
    }

    private static function conflictsWithLine(array $row, float $calculated): bool
    {
        $total = $row['total_amount'] ?? null;
        return is_numeric($total) && (float)$total === 0.0 && ($row['transaction_type'] ?? '') === 'invoice'
            && $calculated > 0 && (float)($row['amount_original'] ?? 0) === 0.0
            && ($row['payment_status'] ?? '') === 'pending' && (float)($row['amount_paid'] ?? 0) === 0.0
            && is_numeric($row['balance_due'] ?? null) && (float)$row['balance_due'] === $calculated;
    }

    public static function requireConsistentInvoiceTotal(array $row): void
    {
        if (self::conflictingInvoiceTotal($row)) {
            throw new \DomainException(lang('Finance.settlementConflictHelp'));
        }
    }

    /** @return array{?float,string,?float,bool} Original amount, unit, rate and display eligibility. */
    public static function original(array $finance, float $total, string $bookedUnit): array
    {
        $booked = ProviderCurrencySummary::currency($bookedUnit);
        $unit = ProviderCurrencySummary::currency($finance['currency'] ?? null);
        $amount = isset($finance['amount_original']) ? (float) $finance['amount_original'] : null;
        $rate = isset($finance['exchange_rate']) ? (float) $finance['exchange_rate'] : null;
        // Migrated rows may also have a default zero total. A positive line with
        // no booked unit is not proof of an original zero at the default rate.
        if ($amount === 0.0 && $rate === 1.0 && $booked === 'UNKNOWN'
            && ($total > 0 || (float) ($finance['amount'] ?? 0) > 0)) {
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

    /** Round a single discount once, in base currency, before tax. */
    public static function invoiceDiscount(float $gross, mixed $input, mixed $mode, array $lines): string
    {
        $input = $input === null || $input === '' ? '0' : $input;
        if (!self::valid($input) || !in_array($mode, [null, 'amount', 'percent'], true)
            || ($mode === 'percent' && (float)$input > 100)) {
            throw new \DomainException(lang('Finance.invalidDiscount'));
        }
        if ((float)$input > 0) {
            foreach ($lines as $line) {
                if ((float)($line['discount_amount'] ?? 0) > 0) {
                    throw new \DomainException(lang('Finance.alreadyDiscounted'));
                }
            }
        }
        if ($mode !== 'percent') return (string)$input;
        return self::percentage($gross, $input);
    }

    /** Both discounts and commissions are stored to two places. Round once at the cent boundary. */
    public static function percentage(float $gross, mixed $input): string
    {
        if (!self::valid($input) || (float)$input > 100) {
            throw new \DomainException(lang('Finance.twoDecimalAmount'));
        }
        [$whole, $fraction] = array_pad(explode('.', (string)$input), 2, '');
        $points = (int)$whole * 100 + (int)str_pad($fraction, 2, '0');
        $cents = InvoiceCorrectionMoney::nonNegative($gross);
        return InvoiceCorrectionMoney::decimal(intdiv($cents * $points + 5000, 10000));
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
