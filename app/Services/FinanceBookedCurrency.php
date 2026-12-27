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
        $query = $this->db->table('finance_payments')->select('id, type, created_at')->where(['clinic_id' => $clinic, 'finance_id' => $id])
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
            foreach ($this->db->table('finance_payments')->select('finance_id,id,type,created_at')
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

    private const SETTLEMENT_TYPES = [
        'create'=>['payment'], 'update'=>['payment'], 'payment'=>['payment'],
        'refund'=>['refund'], 'void'=>['void'], 'write_off'=>['adjustment'],
        'currency_evidence'=>['payment','refund','void','adjustment'],
    ];

    /** Zero identifies the document. Null means the group contains unattributable evidence. */
    public static function bookingProof(array $events, ?string $documentType, array $paymentsById): ?array
    {
        $proof = [];
        foreach ($events as $event) {
            $action = $event['action'] ?? null;
            if (!in_array($action, self::BOOKING_EVENTS, true)) return null;
            $raw = $event['metadata'] ?? null;
            $data = is_string($raw) ? json_decode($raw) : null;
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
            if (!$id || (string)$id !== (string)$data->receipt_id
                || !in_array($paymentsById[$id]['type'] ?? null, self::SETTLEMENT_TYPES[$action] ?? [], true)
                || (in_array($action, ['create','update'], true) && $documentType !== 'expense')) return null;
            // Expense creation books the document and its initial payment in one event,
            // including historic entries predating the initial_expense_payment detail.
            if ($action === 'create') {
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
        $proof = self::bookingProof($events, $parent['transaction_type'] ?? null, array_column($payments, null, 'id'));
        if ($proof === null) {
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

    /** Dated reports also need to flag a contributing payment without its own evidence. */
    public function paymentGap(int $clinic, string $through): string
    {
        return $this->evidence($clinic, 'f.id', 'f.created_at', null, $through);
    }

    /**
     * Return a derived table with id, booked_currency and currency_gap per selected invoice.
     * $through must be a validated cutoff already escaped as an SQL literal.
     */
    public function invoiceEvidence(int $clinic, string $through, array $ids): string
    {
        $ids = self::invoiceIds($ids);
        return $this->evidence($clinic, 'doc.id', 'doc.created_at', null, $through, $ids);
    }

    public static function invoiceIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($id) => $id > 0)));
        if ($ids === []) { throw new \DomainException('Invalid accounting invoice selection.'); }
        return $ids;
    }

    private function evidence(int $clinic, string $id, string $bookedAt, ?string $receipt, ?string $through = null, array $ids = []): string
    {
        $audit = $this->db->escapeIdentifiers($this->db->prefixTable('activity_logs'));
        $payments = $this->db->escapeIdentifiers($this->db->prefixTable('finance_payments'));
        $documents = $this->db->escapeIdentifiers($this->db->prefixTable('finances'));
        $json = "IF(JSON_VALID(booking.metadata), booking.metadata, NULL)";
        $raw = "JSON_EXTRACT({$json}, '$.receipt_id')";
        $recorded = self::recorded('booking');
        $units = implode("','", self::UNITS);
        $actions = implode("','", self::BOOKING_EVENTS);
        // Bound both validated units so JSON and TEXT widths do not force disk temporary tables.
        // Check the full raw values first, including in the settings HAVING clause.
        // Filter before materialization. Keep the column collation so the binary check below sees malformed variants.
        $selection = $ids ? ' AND booking.entity_id IN (' . implode(',', $ids) . ')' : '';
        $events = "(SELECT booking.clinic_id, booking.entity_id, booking.action,
                    booking.metadata IS NOT NULL AND COALESCE(JSON_TYPE({$json}), '')<>'OBJECT' malformed,
                    {$raw} receipt_json, {$recorded} recorded_unit,
                    CAST(IF(BINARY {$recorded} IN ('{$units}'), {$recorded}, NULL) AS CHAR(3)) verified_unit,
                    JSON_TYPE(JSON_EXTRACT({$json}, '$.booked_currency')) unit_type
                FROM {$audit} booking WHERE booking.clinic_id={$clinic} AND booking.entity_type='finance'
                    AND booking.action IN ('{$actions}'){$selection})";
        $raw = 'booking.receipt_json';
        $proved = "JSON_UNQUOTE({$raw})";
        $absent = "COALESCE(JSON_TYPE({$raw}), 'NULL')='NULL'";
        $recorded = 'booking.recorded_unit';
        $settings = $this->db->escapeIdentifiers($this->db->prefixTable('settings'));
        $matches = [];
        foreach (self::SETTLEMENT_TYPES as $event=>$types) {
            $matches[] = "(BINARY booking.action='{$event}' AND BINARY paid.type IN ('".implode("','", $types)."'))";
        }
        $matches = implode(' OR ', $matches);
        $expense = "BINARY doc.transaction_type='expense'";
        $emptyEdit = "BINARY booking.action='update' AND JSON_TYPE({$raw})='NULL'
            AND booking.unit_type='NULL' AND {$expense}";
        $invalid = "CASE
            WHEN booking.action IS NOT NULL AND BINARY booking.action NOT IN ('{$actions}') THEN 1
            WHEN booking.malformed THEN 1
            WHEN {$recorded} IS NULL THEN booking.action='currency_evidence'
            WHEN {$emptyEdit} THEN 0
            WHEN BINARY {$recorded} NOT IN ('{$units}') THEN 1
            WHEN {$absent} THEN BINARY booking.action NOT IN ('create','currency_evidence')
            WHEN JSON_TYPE({$raw}) NOT IN ('INTEGER','STRING') THEN 1
            WHEN booking.action IN ('create','update') AND NOT {$expense} THEN 1
            ELSE paid.id IS NULL OR paid.type IS NULL OR NOT ({$matches}) END";
        // JSON null in a no-payment expense edit is not a unit. Invalid values still
        // poison the group above, independently of which member is being requested.
        $unit = 'booking.verified_unit';
        $document = "MAX(IF(booking.action='create' OR (booking.action='currency_evidence' AND {$absent}), {$unit}, NULL))";
        $own = $receipt === null ? $document : "MAX(IF(paid.id={$receipt}, {$unit}, NULL))";
        $fallback = "IF(pref.since<{$bookedAt}, pref.unit, NULL)";
        // Count distinct targets, not events. If any dated member lacks an audit,
        // the dated unit participates in conflict detection. It never fills a sibling.
        $scope = "sibling.clinic_id={$clinic} AND sibling.finance_id=doc.id";
        $dated = "(SELECT COUNT(*) FROM {$payments} sibling WHERE {$scope} AND sibling.created_at>pref.since)";
        $covered = "COUNT(DISTINCT IF(paid.created_at>pref.since AND {$unit} IS NOT NULL, paid.id, NULL))";
        $documentDate = $receipt === null ? $bookedAt : 'doc.created_at';
        $hasFallback = "(({$document} IS NULL AND {$documentDate}>pref.since) OR {$dated}>{$covered})";
        $conflict = "MAX({$invalid})=1 OR COUNT(DISTINCT BINARY {$unit})>1
            OR (BINARY MAX({$unit})<>BINARY pref.unit AND {$hasFallback})";
        $result = "CASE WHEN {$conflict} THEN 'UNKNOWN' ELSE COALESCE({$own}, {$fallback}) END";
        $filter = "doc.id={$id}";
        if ($through !== null) {
            // A single document-level comparison replaces nested per-payment evidence queries.
            $needed = "(SELECT COUNT(*) FROM {$payments} sibling WHERE {$scope}
                AND sibling.payment_date<={$through} AND sibling.amount<>0
                AND COALESCE(sibling.created_at>pref.since,0)=0)";
            $provedCount = "COUNT(DISTINCT IF(paid.payment_date<={$through} AND paid.amount<>0
                AND COALESCE(paid.created_at>pref.since,0)=0 AND {$unit} IS NOT NULL, paid.id, NULL))";
            $datedPayment = "EXISTS (SELECT 1 FROM {$payments} sibling WHERE {$scope}
                AND sibling.payment_date<={$through} AND sibling.amount<>0 AND sibling.created_at>pref.since)";
            $gap = "CASE WHEN {$conflict} THEN 1
                WHEN COALESCE({$document}, {$fallback}) IS NULL THEN ({$provedCount}>0 OR {$datedPayment})
                ELSE {$needed}>{$provedCount} END";
            if ($ids) {
                $filter = "doc.transaction_type='invoice' AND doc.id IN (" . implode(',', $ids) . ')';
                $result = "doc.id, {$result} booked_currency, {$gap} currency_gap";
            } else {
                $result = $gap;
            }
        }
        return "(SELECT {$result}
            FROM {$documents} doc
            LEFT JOIN (SELECT CAST(MAX(setting_value) AS CHAR(3)) unit, MAX(COALESCE(updated_at,created_at)) since
                FROM {$settings} WHERE clinic_id={$clinic} AND setting_key='currency'
                HAVING COUNT(*)=1 AND BINARY MAX(setting_value) IN ('{$units}')
                    AND MAX(COALESCE(updated_at,created_at))>'0000-00-00 00:00:00') pref ON 1=1
            LEFT JOIN {$events} booking ON booking.clinic_id=doc.clinic_id
                AND booking.entity_id=doc.id
            LEFT JOIN {$payments} paid ON paid.clinic_id=doc.clinic_id AND paid.finance_id=doc.id
                AND paid.id=CAST(IF({$proved} REGEXP '^[1-9][0-9]{0,18}$', {$proved}, NULL) AS UNSIGNED)
                AND paid.id BETWEEN 1 AND ".PHP_INT_MAX." AND BINARY {$proved}=CAST(paid.id AS CHAR)
            WHERE doc.clinic_id={$clinic} AND {$filter}
            GROUP BY doc.id, doc.created_at, pref.unit, pref.since)";
    }
}
