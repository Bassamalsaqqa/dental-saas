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

    /** Zero identifies the document. Null means the group contains unattributable evidence. */
    public static function bookingProof(array $events, ?string $documentType = null): ?array
    {
        $proof = [];
        foreach ($events as $event) {
            $raw = $event['metadata'] ?? null;
            $data = is_string($raw) ? json_decode($raw) : null;
            $action = $event['action'];
            if ($raw !== null && !is_object($data)) return null;
            if (!$data || !property_exists($data, 'booked_currency')) {
                if ($action === 'currency_evidence') return null;
                continue;
            }
            $unit = $data->booked_currency;
            $id = $data->receipt_id ?? null;
            // An expense edit without a new payment writes two nulls.
            if ($action === 'update' && $documentType === 'expense' && property_exists($data, 'receipt_id')
                && $id === null && $unit === null) continue;
            if (!in_array($unit, self::UNITS, true)) return null;
            if ($id === null) {
                if (!in_array($action, ['create', 'currency_evidence'], true)) return null;
                $proof[0][] = $unit;
                continue;
            }
            $id = ClinicSchedulingSettings::positiveInt($id, PHP_INT_MAX);
            if (!$id || (string)$id !== (string)$data->receipt_id) return null;
            // Expense creation books the document and its initial payment in one event,
            // including historic entries predating the initial_expense_payment detail.
            if ($action === 'create') {
                if ($documentType !== 'expense') return null;
                $proof[0][] = $unit;
            }
            $proof[$id][] = $unit;
        }
        return $proof;
    }

    private function verifyBooking(array $setting, array $parent, array $payments, array $events): string
    {
        $unit = $setting['setting_value'];
        $since = $setting['updated_at'] ?? $setting['created_at'] ?? null;
        $proof = self::bookingProof($events, $parent['transaction_type'] ?? null);
        if ($proof === null || array_diff_key($proof, [0=>true] + array_column($payments, null, 'id'))) {
            throw new \DomainException(lang('Finance.settlementConflictHelp'));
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
        $payments = $this->db->escapeIdentifiers($this->db->prefixTable('finance_payments'));
        $documents = $this->db->escapeIdentifiers($this->db->prefixTable('finances'));
        $json = "IF(JSON_VALID(booking.metadata), booking.metadata, NULL)";
        $raw = "JSON_EXTRACT({$json}, '$.receipt_id')";
        $proved = "JSON_UNQUOTE({$raw})";
        $absent = "COALESCE(JSON_TYPE({$raw}), 'NULL')='NULL'";
        $recorded = self::recorded('booking');
        $actions = implode("','", self::BOOKING_EVENTS);
        $units = implode("','", self::UNITS);
        // Match bookingProof. Compare canonical text before any numeric conversion.
        $expense = "EXISTS (SELECT 1 FROM {$documents} doc
            WHERE doc.clinic_id=booking.clinic_id AND doc.id=booking.entity_id AND doc.transaction_type='expense')";
        $invalid = "CASE
            WHEN booking.metadata IS NOT NULL AND COALESCE(JSON_TYPE({$json}), '')<>'OBJECT' THEN 1
            WHEN {$recorded} IS NULL THEN booking.action='currency_evidence'
            WHEN booking.action='update' AND JSON_TYPE({$raw})='NULL' AND JSON_TYPE(JSON_EXTRACT({$json}, '$.booked_currency'))='NULL' AND {$expense} THEN 0
            WHEN BINARY {$recorded} NOT IN ('{$units}') THEN 1
            WHEN {$absent} THEN booking.action NOT IN ('create','currency_evidence')
            WHEN JSON_TYPE({$raw}) NOT IN ('INTEGER','STRING') THEN 1
            WHEN booking.action='create' AND NOT {$expense} THEN 1
            ELSE NOT EXISTS (SELECT 1 FROM {$payments} paid
                WHERE paid.clinic_id=booking.clinic_id AND paid.finance_id=booking.entity_id
                    AND paid.id BETWEEN 1 AND ".PHP_INT_MAX." AND BINARY {$proved}=CAST(paid.id AS CHAR)) END";
        $scope = $receipt === null
            ? "(booking.action='create' OR (booking.action='currency_evidence' AND {$absent}))"
            : "BINARY {$proved}=CAST({$receipt} AS CHAR)";
        $value = "IF({$scope}, {$recorded}, NULL)";
        $at = $this->at($clinic, $bookedAt);
        return "COALESCE((SELECT CASE WHEN MAX({$invalid})=1 THEN 'UNKNOWN'
                WHEN COUNT(DISTINCT BINARY {$value})>1 THEN 'UNKNOWN' ELSE MAX({$value}) END
            FROM {$audit} booking
            WHERE booking.clinic_id={$clinic} AND booking.entity_type='finance' AND booking.entity_id={$id}
                AND booking.action IN ('{$actions}')), {$at})";
    }
}
