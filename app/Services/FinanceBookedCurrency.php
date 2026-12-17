<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/** The original currency and FX rate do not identify the booked currency. */
final class FinanceBookedCurrency
{
    public function __construct(private BaseConnection $db)
    {
    }

    /** Read the tenant setting under the writer's transaction, independent of session caches. */
    private function lockedSetting(int $clinic, ?string $expected): array
    {
        $query = $this->db->table('settings')->where(['clinic_id' => $clinic, 'setting_key' => 'currency'])
            ->getCompiledSelect();
        $rows = $this->db->query($query . ' FOR UPDATE')->getResultArray();
        $unit = $rows[0]['setting_value'] ?? null;
        if (count($rows) !== 1 || !in_array($unit, ['ILS', 'USD', 'EUR', 'GBP', 'JOD'], true)
            || ($expected !== null && $unit !== $expected)) {
            throw new \DomainException(lang('Finance.settlementConflictHelp'));
        }
        return $rows[0];
    }

    public function current(int $clinic, ?string $expected = null): string
    {
        return $this->lockedSetting($clinic, $expected)['setting_value'];
    }

    /** The caller holds the parent lock. All amounts contributing to its balance must agree. */
    public function requireCompatible(int $clinic, int $id, ?string $expected = null): string
    {
        $query = $this->db->table('finances')->where(['clinic_id' => $clinic, 'id' => $id])->getCompiledSelect();
        $parent = $this->db->query($query . ' FOR UPDATE')->getRowArray();
        if (!$parent) {
            throw new \DomainException(lang('Finance.settlementConflictHelp'));
        }
        $query = $this->db->table('finance_payments')->select('id, created_at')->where(['clinic_id' => $clinic, 'finance_id' => $id])
            ->orderBy('id')->getCompiledSelect();
        $payments = $this->db->query($query . ' FOR UPDATE')->getResultArray();
        $setting = $this->lockedSetting($clinic, $expected);
        $unit = $setting['setting_value'];
        $since = $setting['updated_at'] ?? $setting['created_at'] ?? null;
        $query = $this->db->table('activity_logs')->select('action, metadata')->where(['clinic_id' => $clinic, 'entity_type' => 'finance', 'entity_id' => $id])
            ->whereIn('action', ['create', 'payment', 'refund', 'void', 'write_off', 'update'])->getCompiledSelect();
        $proof = [];
        foreach ($this->db->query($query . ' FOR UPDATE')->getResultArray() as $event) {
            $data = json_decode($event['metadata'] ?? '', true);
            if (!is_array($data) || !array_key_exists('booked_currency', $data)) {
                continue;
            }
            if ($event['action'] === 'create') {
                $proof[0][] = $data['booked_currency'];
            }
            if (isset($data['receipt_id']) && (is_int($data['receipt_id']) || is_string($data['receipt_id']))
                && preg_match('/^[1-9][0-9]*$/D', (string) $data['receipt_id'])) {
                $proof[(string) $data['receipt_id']][] = $data['booked_currency'];
            }
        }
        foreach (array_merge([$parent], $payments) as $index => $entry) {
            $recorded = $proof[$index === 0 ? 0 : $entry['id']] ?? [];
            $dated = $since && $since > '0000-00-00 00:00:00' && $since < ($entry['created_at'] ?? '');
            if ($recorded ? array_filter($recorded, static fn ($value) => $value !== $unit) : !$dated) {
                throw new \DomainException(lang('Finance.settlementConflictHelp'));
            }
        }
        return $unit;
    }

    public static function changesMoney(array $before, array $update): bool
    {
        if (isset($update['currency']) && $update['currency'] !== $before['currency']) {
            return true;
        }
        foreach (['amount', 'amount_original', 'exchange_rate', 'discount_amount', 'tax_percentage', 'tax_amount', 'amount_paid', 'balance_due'] as $field) {
            if (isset($update[$field]) && (float) $update[$field] !== (float) ($before[$field] ?? 0)) {
                return true;
            }
        }
        return false;
    }

    public static function normalizedUnit(string $column): string
    {
        // PHP trim() also strips these five control bytes. Replacing them
        // with spaces leaves embedded whitespace invalid, just like the reader.
        $value = $column;
        foreach ([0, 9, 10, 11, 13] as $byte) {
            $value = "REPLACE({$value},CHAR({$byte}),' ')";
        }
        $value = "TRIM({$value})";
        return "CAST(IF(BINARY {$value} REGEXP '^[A-Za-z]{3}$', UPPER(CONVERT({$value} USING utf8mb4)), 'UNKNOWN') AS CHAR(7))";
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

    public function documentUnit(int $clinic, int $id): ?string
    {
        $expression = $this->document($clinic, 'f.id', 'f.created_at');
        return $this->db->table('finances f')->select($expression . ' AS unit', false)
            ->where(['f.clinic_id' => $clinic, 'f.id' => $id])->get()->getRow('unit');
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
