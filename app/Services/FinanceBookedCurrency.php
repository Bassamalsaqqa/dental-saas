<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/** The original currency and FX rate do not identify the booked currency. */
final class FinanceBookedCurrency
{
    public const UNITS = ['ILS', 'USD', 'EUR', 'GBP', 'JOD'];

    public function __construct(private BaseConnection $db)
    {
    }

    /** Read the tenant setting under the writer's transaction, independent of session caches. */
    private function lockedSetting(int $clinic, ?string $expected): array
    {
        $query = $this->db->table('settings')->where(['clinic_id' => $clinic, 'setting_key' => 'currency'])
            ->getCompiledSelect();
        $rows = $this->db->query($query . ' FOR UPDATE')->getResultArray();
        return $this->validatedSetting($rows, $expected);
    }

    private function validatedSetting(array $rows, ?string $expected): array
    {
        $unit = $rows[0]['setting_value'] ?? null;
        if (count($rows) !== 1 || !in_array($unit, self::UNITS, true)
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
        $query = $this->db->table('activity_logs')->select('action, metadata')->where(['clinic_id' => $clinic, 'entity_type' => 'finance', 'entity_id' => $id])
            ->whereIn('action', self::BOOKING_EVENTS)->getCompiledSelect();
        return $this->verifyBooking($setting, $parent, $payments, $this->db->query($query . ' FOR UPDATE')->getResultArray());
    }

    /** Read-only reports cannot assume a session currency or a default unit. */
    public function reportingUnit(int $clinic): ?string
    {
        $rows = $this->db->table('settings')->select('setting_value')
            ->where(['clinic_id' => $clinic, 'setting_key' => 'currency'])->get(2)->getResultArray();
        try {
            return $this->validatedSetting($rows, null)['setting_value'];
        } catch (\DomainException) {
            return null;
        }
    }

    /**
     * Preview without writer locks. Callers that already read the complete clinic-scoped
     * settlement history may pass it grouped by parent. Never pass a dated or paged subset.
     * The writer always repeats verification under lock.
     */
    public function compatibleActions(int $clinic, array $parents, string $expected, ?array $payments = null): array
    {
        if (!$parents) {
            return [];
        }
        try {
            $setting = $this->validatedSetting($this->db->table('settings')
                ->where(['clinic_id'=>$clinic, 'setting_key'=>'currency'])->get()->getResultArray(), $expected);
        } catch (\DomainException $error) {
            return [];
        }
        $ids = array_column($parents, 'id');
        $events = $valid = [];
        if ($payments === null) {
            $payments = [];
            foreach ($this->db->table('finance_payments')->select('finance_id,id,created_at')
                ->where('clinic_id', $clinic)->whereIn('finance_id', $ids)->get()->getResultArray() as $row) {
                $payments[$row['finance_id']][] = $row;
            }
        }
        foreach ($this->db->table('activity_logs')->select('entity_id,action,metadata')
            ->where(['clinic_id'=>$clinic, 'entity_type'=>'finance'])->whereIn('entity_id', $ids)
            ->whereIn('action', self::BOOKING_EVENTS)->get()->getResultArray() as $event) {
            $events[$event['entity_id']][] = $event;
        }
        foreach ($parents as $parent) {
            $id = $parent['id'];
            try {
                $this->verifyBooking($setting, $parent, $payments[$id] ?? [], $events[$id] ?? []);
                $valid[$id] = true;
            } catch (\DomainException $error) {
                $valid[$id] = false;
            }
        }
        return $valid;
    }

    public const BOOKING_EVENTS = ['create', 'payment', 'refund', 'void', 'write_off', 'update', 'currency_evidence'];

    /** Scoped booking events, keyed by receipt ID with zero reserved for the parent. */
    public static function bookingProof(array $events): array
    {
        $proof = [];
        foreach ($events as $event) {
            $data = json_decode($event['metadata'] ?? '', true);
            if (!is_array($data) || !array_key_exists('booked_currency', $data)) {
                continue;
            }
            if ($event['action'] === 'create' || ($event['action'] === 'currency_evidence' && !isset($data['receipt_id']))) {
                $proof[0][] = $data['booked_currency'];
            }
            if (isset($data['receipt_id']) && (is_int($data['receipt_id']) || is_string($data['receipt_id']))
                && preg_match('/^[1-9][0-9]*$/D', (string) $data['receipt_id'])) {
                $proof[(string) $data['receipt_id']][] = $data['booked_currency'];
            }
        }
        return $proof;
    }

    private function verifyBooking(array $setting, array $parent, array $payments, array $events): string
    {
        $unit = $setting['setting_value'];
        $since = $setting['updated_at'] ?? $setting['created_at'] ?? null;
        $proof = self::bookingProof($events);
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

    /** A reversal books its own compensating row. Legacy transfers predate audit evidence. */
    public function transfer(int $clinic, string $alias = 'ft'): string
    {
        $audit = $this->db->escapeIdentifiers($this->db->prefixTable('activity_logs'));
        $recorded = self::recorded('booking');
        $at = $this->at($clinic, $alias . '.created_at');
        return "COALESCE((SELECT CASE WHEN COUNT(*) = 1 AND BINARY MAX({$recorded}) REGEXP '^[A-Z]{3}$'
                THEN MAX({$recorded}) ELSE 'UNKNOWN' END FROM {$audit} booking
            WHERE booking.clinic_id={$clinic} AND booking.entity_type='finance_transfer'
                AND booking.entity_id={$alias}.id AND booking.action IN ('transfer_create','transfer_reverse')
            HAVING COUNT(*) > 0), {$at})";
    }

    /** Receipt identity ties the recorded unit to exactly one cash event. */
    public function receipt(int $clinic, string $alias): string
    {
        return $this->evidence($clinic, $alias . '.finance_id', $alias . '.created_at', $alias . '.id');
    }

    public function documentUnit(int $clinic, int $id): ?string
    {
        $expression = $this->document($clinic, 'f.id', 'f.created_at');
        return $this->db->table('finances f')->select($expression . ' AS unit', false)
            ->where(['f.clinic_id' => $clinic, 'f.id' => $id])->get()->getRow('unit');
    }

    public function document(int $clinic, string $id, string $bookedAt): string
    {
        return $this->evidence($clinic, $id, $bookedAt, null);
    }

    private function evidence(int $clinic, string $id, string $bookedAt, ?string $receipt): string
    {
        $audit = $this->db->escapeIdentifiers($this->db->prefixTable('activity_logs'));
        $recorded = self::recorded('booking');
        $proved = "JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(booking.metadata), booking.metadata, NULL), '$.receipt_id'))";
        $actions = implode("','", self::BOOKING_EVENTS);
        $scope = $receipt === null
            ? "(booking.action='create' OR (booking.action='currency_evidence' AND ({$proved} IS NULL OR JSON_TYPE(JSON_EXTRACT(IF(JSON_VALID(booking.metadata), booking.metadata, NULL), '$.receipt_id'))='NULL')))"
            : "booking.action IN ('{$actions}') AND {$proved}=CAST({$receipt} AS CHAR)";
        $at = $this->at($clinic, $bookedAt);
        return "COALESCE((SELECT CASE WHEN COUNT(DISTINCT BINARY {$recorded})=1
                AND BINARY MAX({$recorded}) REGEXP '^[A-Z]{3}$' THEN MAX({$recorded}) ELSE 'UNKNOWN' END
            FROM {$audit} booking
            WHERE booking.clinic_id={$clinic} AND booking.entity_type='finance' AND booking.entity_id={$id}
                AND {$scope} AND {$recorded} IS NOT NULL HAVING COUNT(*)>0), {$at})";
    }
}
