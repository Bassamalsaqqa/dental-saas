<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/** The original currency and FX rate do not identify the booked currency. */
final class FinanceBookedCurrency
{
    public function __construct(private BaseConnection $db)
    {
    }

    public static function recorded(string $alias): string
    {
        return "JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID({$alias}.metadata), {$alias}.metadata, NULL), '$.booked_currency'))";
    }

    /** SQL expression for readers using the booking timestamp of persisted amounts. */
    public function at(int $clinic, string $bookedAt): string
    {
        $table = $this->db->escapeIdentifiers($this->db->prefixTable('settings'));
        return "(SELECT setting_value FROM {$table} currency_setting
            WHERE currency_setting.clinic_id={$clinic} AND currency_setting.setting_key='currency'
                AND COALESCE(currency_setting.updated_at,currency_setting.created_at)<{$bookedAt}
            LIMIT 1)";
    }

    /** Receipt identity ties the recorded unit to exactly one cash event. */
    public function receipt(int $clinic, string $alias): string
    {
        $audit = $this->db->escapeIdentifiers($this->db->prefixTable('activity_logs'));
        $recorded = self::recorded('booking');
        $proved = "JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(booking.metadata), booking.metadata, NULL), '$.receipt_id'))";
        $at = $this->at($clinic, $alias . '.created_at');
        return "COALESCE((SELECT {$recorded} FROM {$audit} booking
            WHERE booking.clinic_id={$clinic} AND booking.entity_type='finance'
                AND booking.entity_id={$alias}.finance_id AND booking.action IN ('create','payment','refund','void','write_off','update')
                AND {$proved}=CAST({$alias}.id AS CHAR) AND {$recorded} IS NOT NULL
            ORDER BY booking.id LIMIT 1), {$at})";
    }

    public function document(int $clinic, string $id, string $bookedAt): string
    {
        $audit = $this->db->escapeIdentifiers($this->db->prefixTable('activity_logs'));
        $recorded = self::recorded('booking');
        $at = $this->at($clinic, $bookedAt);
        return "COALESCE((SELECT {$recorded} FROM {$audit} booking
            WHERE booking.clinic_id={$clinic} AND booking.entity_type='finance' AND booking.entity_id={$id}
                AND booking.action='create' AND {$recorded} IS NOT NULL
            ORDER BY booking.id LIMIT 1), {$at})";
    }
}
