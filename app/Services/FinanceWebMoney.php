<?php

namespace App\Services;

/** Clinic web input and presentation only. Stored evidence and API scales are independent. */
final class FinanceWebMoney
{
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

    public static function precise(mixed $value): bool
    {
        return is_numeric($value) && (float) $value !== round((float) $value, 2);
    }
}
