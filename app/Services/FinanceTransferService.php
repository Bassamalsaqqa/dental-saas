<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\InvoiceCorrectionMoney as Money;
use CodeIgniter\Database\BaseConnection;

/**
 * Clinic-locked Treasury transfer writer and single compensating reversal service.
 * Reuses existing finance_liquidity_transfers, finance_settlement_requests and activity_logs
 * without new migrations or co-opting related_finance_id.
 */
final class FinanceTransferService
{
    public const OP_CREATE = 'transfer_create';
    public const OP_REVERSE = 'transfer_reverse';
    public const OP_COMPENSATION = 'transfer_compensation';
    public const ENTITY_TYPE = 'finance_transfer';
    public const TYPES = [
        'cash_deposit_to_bank',
        'bank_withdrawal_to_safe',
        'check_deposit_to_bank',
        'internal_transfer',
    ];
    public const SUPPORTED_CURRENCIES = ['ILS', 'USD', 'EUR', 'GBP', 'JOD'];

    public function __construct(private BaseConnection $db) {}

    public static function reverseKey(int $clinic, int $originalId): string
    {
        return 'v1.' . $clinic . '.transfer_reverse.once.' . $originalId;
    }

    public static function compensatingKey(int $clinic, int $compensatingId): string
    {
        return 'v1.' . $clinic . '.transfer_reverse.comp.' . $compensatingId;
    }

    public static function createKey(int $clinic, int $actor, string $clientKey): string
    {
        return 'v1.' . $clinic . '.' . $actor . '.transfer_create.' . $clientKey;
    }

    public static function isClientKey(mixed $key): bool
    {
        return is_string($key) && preg_match('/^[a-f0-9]{32}$/D', $key) === 1;
    }

    public static function normalizeReason(mixed $reason): string
    {
        if (!is_string($reason)) {
            throw new FinanceSettlementConflict('TRANSFER_REASON_REQUIRED', 400);
        }
        $trimmed = trim($reason);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/u', $trimmed)
            || !preg_match('/[^\s\p{C}]/u', $trimmed) || mb_strlen($trimmed) > 240) {
            throw new FinanceSettlementConflict('TRANSFER_REASON_REQUIRED', 400);
        }
        return $trimmed;
    }

    public static function normalizeAmount(mixed $value): string
    {
        if (!is_scalar($value) || is_bool($value) || !FinanceWebMoney::valid($value)) {
            throw new FinanceSettlementConflict('TRANSFER_INVALID_AMOUNT', 400);
        }
        try {
            $cents = Money::nonNegative((string) $value);
        } catch (\DomainException) {
            throw new FinanceSettlementConflict('TRANSFER_INVALID_AMOUNT', 400);
        }
        if ($cents <= 0) {
            throw new FinanceSettlementConflict('TRANSFER_INVALID_AMOUNT', 400);
        }
        return Money::decimal($cents);
    }

    /** @return array{from_account:string,to_account:string,amount:string,amount_cents:int,transfer_type:string} */
    public static function compensatingLeg(array $original): array
    {
        $treasury = new FinanceTreasuryService();
        $from = (string) ($original['from_account'] ?? '');
        $to = (string) ($original['to_account'] ?? '');
        if (!$treasury->isValidLiquidityAccount($from)
            || !$treasury->isValidLiquidityAccount($to)
            || $from === $to) {
            throw new FinanceSettlementConflict('TRANSFER_ACCOUNTS_INVALID', 409);
        }
        $amount = self::normalizeAmount($original['amount'] ?? null);
        return [
            'from_account' => $to,
            'to_account' => $from,
            'amount' => $amount,
            'amount_cents' => Money::nonNegative($amount),
            'transfer_type' => 'internal_transfer',
        ];
    }

    /** @return array{from_account:string,to_account:string,amount:string,transfer_date:string,transfer_type:string,notes:string} */
    public static function validateCreateInput(array $input, string $defaultDate): array
    {
        $treasury = new FinanceTreasuryService();
        $from = (string) ($input['from_account'] ?? '');
        $to = (string) ($input['to_account'] ?? '');
        $type = (string) ($input['transfer_type'] ?? '');
        if (!$treasury->isValidLiquidityAccount($from)
            || !$treasury->isValidLiquidityAccount($to)
            || $from === $to) {
            throw new FinanceSettlementConflict('TRANSFER_ACCOUNTS_INVALID', 400);
        }
        if (!in_array($type, self::TYPES, true)) {
            throw new FinanceSettlementConflict('TRANSFER_TYPE_INVALID', 400);
        }
        $amount = self::normalizeAmount($input['amount'] ?? null);
        $rawDate = $input['transfer_date'] ?? null;
        if ($rawDate === null || $rawDate === '') {
            $transferDate = $defaultDate;
        } elseif (is_string($rawDate) && ClinicSchedulingSettings::validDate(trim($rawDate))) {
            $transferDate = trim($rawDate);
        } else {
            throw new FinanceSettlementConflict('TRANSFER_DATE_INVALID', 400);
        }
        $notes = $input['notes'] ?? '';
        if (!is_string($notes) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $notes) || mb_strlen(trim($notes)) > 1000) {
            throw new FinanceSettlementConflict('TRANSFER_NOTES_INVALID', 400);
        }
        return [
            'from_account' => $from,
            'to_account' => $to,
            'amount' => $amount,
            'transfer_date' => $transferDate,
            'transfer_type' => $type,
            'notes' => trim($notes),
        ];
    }

    public function requireSchema(): void
    {
        (new FinanceSettlementRequestService($this->db))->requireSchema();
        $table = $this->db->prefixTable('finance_liquidity_transfers');
        $engine = $this->db->query(
            'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',
            [$table]
        )->getRowArray();
        if (strtoupper((string) ($engine['ENGINE'] ?? '')) !== 'INNODB') {
            throw new FinanceSettlementConflict('SETTLEMENT_SCHEMA_REQUIRED', 503);
        }
    }

    /**
     * Read immutable reversal links for the displayed transfer window without N+1 queries.
     * @return array{available:bool,reversed_by:array<int,array>,reverses:array<int,array>}
     */
    public function reversalMap(int $clinic, array $transfers): array
    {
        $map = ['available' => false, 'reversed_by' => [], 'reverses' => []];
        if ($clinic < 1 || !$this->db->tableExists('finance_settlement_requests')) {
            return $map;
        }
        $map['available'] = true;
        $ids = array_values(array_unique(array_filter(array_map(static fn(array $r): int => (int) ($r['id'] ?? 0), $transfers))));
        if (!$ids) {
            return $map;
        }

        $keys = [];
        foreach ($ids as $id) {
            $keys[] = self::reverseKey($clinic, $id);
            $keys[] = self::compensatingKey($clinic, $id);
        }
        foreach (array_chunk($keys, 100) as $chunk) {
            $rows = $this->db->table('finance_settlement_requests')
                ->select('operation, request_key, result_json, terms_hash, completed_at')
                ->where('clinic_id', $clinic)
                ->whereIn('operation', [self::OP_REVERSE, self::OP_COMPENSATION])
                ->where('completed_at IS NOT NULL', null, false)
                ->whereIn('request_key', $chunk)
                ->get()->getResultArray();
            foreach ($rows as $row) {
                $json = (string) ($row['result_json'] ?? '');
                if ($json === '' || !hash_equals((string) ($row['terms_hash'] ?? ''), hash('sha256', $json))) {
                    continue;
                }
                $data = json_decode($json, true);
                if (!is_array($data)) {
                    continue;
                }
                $origId = (int) ($data['original_transfer_id'] ?? 0);
                $compId = (int) ($data['id'] ?? 0);
                if ($origId > 0 && $compId > 0) {
                    $info = [
                        'original_id' => $origId,
                        'compensating_id' => $compId,
                        'original_date' => (string) ($data['original_transfer_date'] ?? ''),
                        'date' => (string) ($data['transfer_date'] ?? ''),
                        'reason' => (string) ($data['reason'] ?? ''),
                        'recorded_at' => (string) ($data['recorded_at'] ?? ($row['completed_at'] ?? '')),
                    ];
                    if (($row['operation'] ?? '') === self::OP_REVERSE) {
                        $map['reversed_by'][$origId] = $info;
                    }
                    $map['reverses'][$compId] = $info;
                }
            }
        }

        // Also detect compensating rows directly in activity_logs in case a compensating row's original fell outside this window.
        foreach (array_chunk($ids, 100) as $chunk) {
            $logs = $this->db->table('activity_logs')
                ->select('entity_id, metadata, created_at')
                ->where(['clinic_id' => $clinic, 'entity_type' => self::ENTITY_TYPE, 'action' => self::OP_REVERSE])
                ->whereIn('entity_id', $chunk)
                ->get()->getResultArray();
            foreach ($logs as $log) {
                $meta = json_decode((string) ($log['metadata'] ?? ''), true);
                if (!is_array($meta)) {
                    continue;
                }
                $compId = (int) ($log['entity_id'] ?? 0);
                $origId = (int) ($meta['original_transfer_id'] ?? 0);
                if ($compId > 0 && $origId > 0 && !isset($map['reverses'][$compId])) {
                    $map['reverses'][$compId] = [
                        'original_id' => $origId,
                        'compensating_id' => $compId,
                        'original_date' => (string) ($meta['original_transfer_date'] ?? ''),
                        'date' => (string) ($meta['transfer_date'] ?? ''),
                        'reason' => (string) ($meta['reason'] ?? ''),
                        'recorded_at' => (string) ($meta['recorded_at'] ?? ($log['created_at'] ?? '')),
                    ];
                }
            }
        }

        return $map;
    }

    private static function requireCreateCurrency(mixed $expected, string $locked): void
    {
        if ($expected !== $locked) {
            throw new FinanceSettlementConflict('TRANSFER_CURRENCY_CHANGED', 409);
        }
    }

    private static function replayCreate(array $existing, int $actor, array $normalized, mixed $expected): array
    {
        $json = (string) ($existing['result_json'] ?? '');
        if (($existing['completed_at'] ?? null) === null
            || ($existing['operation'] ?? '') !== self::OP_CREATE
            || (int) ($existing['actor_id'] ?? 0) !== $actor
            || $json === ''
            || !hash_equals((string) ($existing['terms_hash'] ?? ''), hash('sha256', $json))) {
            throw new FinanceSettlementConflict('SETTLEMENT_IDENTITY_CONFLICT', 409);
        }
        $result = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $booked = is_array($result) ? ($result['booked_currency'] ?? null) : null;
        if (!is_array($result) || !in_array($booked, self::SUPPORTED_CURRENCIES, true) || ($expected !== null && $expected !== $booked)) {
            throw new FinanceSettlementConflict('SETTLEMENT_IDENTITY_CONFLICT', 409);
        }

        // Only pre-binding requests can replay without a unit. Their hash-checked result still proves the booking.
        $stored = (string) ($existing['input_hash'] ?? '');
        if (!hash_equals($stored, self::createInputHash($actor, $normalized))
            && ($expected === null || !hash_equals($stored, self::createInputHash($actor, $normalized, $booked)))) {
            throw new FinanceSettlementConflict('SETTLEMENT_IDENTITY_CONFLICT', 409);
        }
        return $result + ['replayed' => true];
    }

    private static function createInputHash(int $actor, array $normalized, ?string $currency = null): string
    {
        if ($currency !== null) {
            $normalized['expected_currency'] = $currency;
        }
        return hash('sha256', json_encode([$actor, $normalized], JSON_THROW_ON_ERROR));
    }

    /** Idempotent clinic-locked transfer creation. Legacy callers omitting $clientKey keep working. */
    public function create(int $clinic, int $actor, array $input, ?string $clientKey = null): array
    {
        if ($clinic < 1 || $actor < 1) {
            throw new FinanceSettlementConflict('SETTLEMENT_CONTEXT_REQUIRED', 400);
        }
        $hasClientKey = $clientKey !== null && $clientKey !== '';
        if ($hasClientKey && !self::isClientKey($clientKey)) {
            throw new FinanceSettlementConflict('SETTLEMENT_CONTEXT_REQUIRED', 400);
        }
        $this->requireSchema();
        if ($this->db->transDepth || !$this->db->transBegin()) {
            throw new \DomainException('Transfer creation requires a fresh transaction.');
        }

        try {
            $this->lockClinicAndAuthorize($clinic, $actor, 'create');

            $today = $this->lockedToday($clinic);
            $normalized = self::validateCreateInput($input, $today);
            $amountCents = Money::nonNegative($normalized['amount']);
            $targetHash = hash('sha256', json_encode([self::OP_CREATE, $clinic], JSON_THROW_ON_ERROR));
            $expected = $input['expected_currency'] ?? null;
            $durableKey = $hasClientKey
                ? self::createKey($clinic, $actor, (string) $clientKey)
                : ('v1.' . $clinic . '.' . $actor . '.transfer_create.srv.' . bin2hex(random_bytes(16)));

            if ($hasClientKey) {
                $existingSql = $this->db->table('finance_settlement_requests')
                    ->where(['clinic_id' => $clinic, 'request_key' => $durableKey])
                    ->getCompiledSelect();
                $existing = $this->db->query($existingSql . ' FOR UPDATE')->getRowArray();
                if ($existing) {
                    $replay = self::replayCreate($existing, $actor, $normalized, $expected);
                    $this->db->transRollback();
                    return $replay;
                }
            }

            $unit = $this->lockedCurrency($clinic);
            self::requireCreateCurrency($expected, $unit);
            $inputHash = self::createInputHash($actor, $normalized, $unit);
            $now = date('Y-m-d H:i:s');
            $recordedAt = date(DATE_ATOM);

            if (!$this->db->table('finance_settlement_requests')->insert([
                'clinic_id' => $clinic,
                'actor_id' => $actor,
                'operation' => self::OP_CREATE,
                'target_hash' => $targetHash,
                'request_key' => $durableKey,
                'input_hash' => $inputHash,
                'expected_revision' => $inputHash,
                'created_at' => $now,
            ])) {
                throw new \RuntimeException('Unable to claim transfer request identity.');
            }
            $claimId = (int) $this->db->insertID();

            if (!$this->db->table('finance_liquidity_transfers')->insert([
                'clinic_id' => $clinic,
                'from_account' => $normalized['from_account'],
                'to_account' => $normalized['to_account'],
                'amount' => $normalized['amount'],
                'transfer_date' => $normalized['transfer_date'],
                'transfer_type' => $normalized['transfer_type'],
                'notes' => $normalized['notes'],
                'related_finance_id' => null,
                'created_by' => $actor,
                'created_at' => $now,
                'updated_at' => $now,
            ])) {
                throw new \RuntimeException('Unable to insert liquidity transfer.');
            }
            $transferId = (int) $this->db->insertID();

            $result = [
                'id' => $transferId,
                'operation' => self::OP_CREATE,
                'from_account' => $normalized['from_account'],
                'to_account' => $normalized['to_account'],
                'amount' => $normalized['amount'],
                'amount_cents' => $amountCents,
                'transfer_date' => $normalized['transfer_date'],
                'transfer_type' => $normalized['transfer_type'],
                'booked_currency' => $unit,
                'recorded_at' => $recordedAt,
                'request_key' => $durableKey,
                'client_request_key' => $hasClientKey ? $clientKey : null,
            ];
            $resultJson = json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $meta = $result + [
                'notes' => $normalized['notes'],
                'input_hash' => $inputHash,
                'audit_context' => ['channel' => 'web', 'at' => $recordedAt],
            ];
            if (!$this->db->table('activity_logs')->insert([
                'clinic_id' => $clinic,
                'user_id' => $actor,
                'action' => self::OP_CREATE,
                'entity_type' => self::ENTITY_TYPE,
                'entity_id' => $transferId,
                'description' => self::OP_CREATE,
                'metadata' => json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'ip_address' => $this->requestIp(),
                'created_at' => $now,
                'updated_at' => $now,
            ])) {
                throw new \RuntimeException('Unable to record transfer audit log.');
            }

            if (!$this->db->table('finance_settlement_requests')
                ->where(['id' => $claimId, 'clinic_id' => $clinic])
                ->update([
                    'result_json' => $resultJson,
                    'terms_hash' => hash('sha256', $resultJson),
                    'completed_at' => $now,
                ]) || !$this->db->transStatus() || !$this->db->transCommit()) {
                throw new \RuntimeException('Unable to finalize transfer request.');
            }

            return $result + ['replayed' => false];
        } catch (\Throwable $e) {
            if ($this->db->transDepth > 0) {
                $this->db->transRollback();
            }
            throw $e;
        }
    }

    /**
     * Two-step preview ($revision === null) and confirm ($revision !== null) for a single linked
     * compensating transfer that restores both legs without deleting or modifying history.
     */
    public function reverse(int $clinic, int $actor, int $originalId, array $input, ?string $revision = null): array
    {
        if ($clinic < 1 || $actor < 1 || $originalId < 1 || !self::isClientKey($input['key'] ?? null)) {
            throw new FinanceSettlementConflict('SETTLEMENT_CONTEXT_REQUIRED', 400);
        }
        $clientKey = (string) $input['key'];
        $reason = self::normalizeReason($input['reason'] ?? null);
        $this->requireSchema();
        if ($this->db->transDepth || !$this->db->transBegin()) {
            throw new \DomainException('Transfer reversal requires a fresh transaction.');
        }

        try {
            $this->lockClinicAndAuthorize($clinic, $actor, 'edit');

            $onceKey = self::reverseKey($clinic, $originalId);
            $inputHash = hash('sha256', json_encode([$actor, $originalId, $reason, $clientKey], JSON_THROW_ON_ERROR));

            $existingSql = $this->db->table('finance_settlement_requests')
                ->where(['clinic_id' => $clinic, 'request_key' => $onceKey])
                ->getCompiledSelect();
            $existing = $this->db->query($existingSql . ' FOR UPDATE')->getRowArray();
            if ($existing) {
                $json = (string) ($existing['result_json'] ?? '');
                $decoded = $json !== '' && hash_equals((string) ($existing['terms_hash'] ?? ''), hash('sha256', $json))
                    ? json_decode($json, true)
                    : null;
                if ($revision !== null
                    && ($existing['completed_at'] ?? null) !== null
                    && (int) ($existing['actor_id'] ?? 0) === $actor
                    && is_array($decoded)
                    && hash_equals((string) ($existing['input_hash'] ?? ''), $inputHash)) {
                    $this->db->transRollback();
                    return $decoded + ['replayed' => true];
                }
                if (is_array($decoded) && ($decoded['client_request_key'] ?? null) === $clientKey) {
                    throw new FinanceSettlementConflict('SETTLEMENT_IDENTITY_CONFLICT', 409);
                }
                throw new FinanceSettlementConflict('TRANSFER_ALREADY_REVERSED', 409);
            }

            // Durable unique-indexed marker protects compensating transfers even if their audit row is lost.
            $compSql = $this->db->table('finance_settlement_requests')
                ->select('id')
                ->where(['clinic_id' => $clinic, 'request_key' => self::compensatingKey($clinic, $originalId)])
                ->getCompiledSelect();
            if ($this->db->query($compSql . ' FOR UPDATE')->getRowArray()) {
                throw new FinanceSettlementConflict('TRANSFER_IS_REVERSAL', 409);
            }

            // Indexed point check catches legacy compensating rows written before compensatingKey existed.
            $isReversalRow = $this->db->table('activity_logs')
                ->select('id')
                ->where([
                    'clinic_id' => $clinic,
                    'entity_type' => self::ENTITY_TYPE,
                    'action' => self::OP_REVERSE,
                    'entity_id' => $originalId,
                ])
                ->get(1)->getRowArray();
            if ($isReversalRow) {
                throw new FinanceSettlementConflict('TRANSFER_IS_REVERSAL', 409);
            }

            $origSql = $this->db->table('finance_liquidity_transfers ft')
                ->select('ft.*')
                ->where(['ft.clinic_id' => $clinic, 'ft.id' => $originalId])
                ->getCompiledSelect();
            $original = $this->db->query($origSql . ' FOR UPDATE')->getRowArray();
            if (!$original) {
                throw new FinanceSettlementConflict('TRANSFER_NOT_FOUND', 404);
            }
            if (!empty($original['related_finance_id'])) {
                throw new FinanceSettlementConflict('TRANSFER_FINANCE_LINKED', 409);
            }

            $currentUnit = $this->lockedCurrency($clinic);
            $currencyExpr = (new FinanceBookedCurrency($this->db))->transfer($clinic, 'ft');
            $provenance = $this->db->table('finance_liquidity_transfers ft')
                ->select("{$currencyExpr} AS booked_currency", false)
                ->where(['ft.clinic_id' => $clinic, 'ft.id' => $originalId])
                ->get(1)->getRowArray();
            $originalUnit = $provenance['booked_currency'] ?? null;
            if (!is_string($originalUnit) || !in_array($originalUnit, self::SUPPORTED_CURRENCIES, true)
                || $originalUnit !== $currentUnit) {
                throw new FinanceSettlementConflict('TRANSFER_CURRENCY_UNAVAILABLE', 409);
            }

            $leg = self::compensatingLeg($original);
            $deltas = [
                $leg['from_account'] => Money::decimal(-$leg['amount_cents']),
                $leg['to_account'] => Money::decimal($leg['amount_cents']),
            ];
            $today = $this->lockedToday($clinic);
            $originalDate = (string) ($original['transfer_date'] ?? '');
            if (!ClinicSchedulingSettings::validDate($originalDate)) {
                throw new FinanceSettlementConflict('TRANSFER_DATE_INVALID', 409);
            }
            if ($originalDate > $today) {
                throw new FinanceSettlementConflict('TRANSFER_FUTURE_DATE', 409);
            }
            $recordedAt = date(DATE_ATOM);

            $current = hash('sha256', json_encode([
                $clinic, $actor, $clientKey, $originalId,
                $original['from_account'], $original['to_account'], $leg['amount'],
                $originalDate, $original['transfer_type'], $original['notes'], $original['created_at'],
                $leg, $deltas, $today, $originalUnit, $currentUnit, $reason,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            if ($revision !== null && !hash_equals($current, $revision)) {
                throw new FinanceSettlementConflict('SETTLEMENT_STALE', 409);
            }

            if ($revision === null) {
                // Present only the immutable two-leg transfer delta; never read fluctuating account balances.
                $this->db->transRollback();
                return [
                    'current' => $current,
                    'original_transfer_id' => $originalId,
                    'original_transfer_date' => $originalDate,
                    'original_transfer_type' => (string) ($original['transfer_type'] ?? 'internal_transfer'),
                    'original_from_account' => (string) $original['from_account'],
                    'original_to_account' => (string) $original['to_account'],
                    'original_notes' => (string) ($original['notes'] ?? ''),
                    'from_account' => $leg['from_account'],
                    'to_account' => $leg['to_account'],
                    'amount' => $leg['amount'],
                    'amount_cents' => $leg['amount_cents'],
                    'deltas' => $deltas,
                    'transfer_type' => $leg['transfer_type'],
                    'effective_date' => $today,
                    'currency' => $originalUnit,
                    'reason' => $reason,
                    'recorded_at' => $recordedAt,
                    'money_changed' => '0.00',
                    'key' => $clientKey,
                ];
            }

            $now = date('Y-m-d H:i:s');
            $targetHash = hash('sha256', json_encode([self::OP_REVERSE, $originalId], JSON_THROW_ON_ERROR));
            if (!$this->db->table('finance_settlement_requests')->insert([
                'clinic_id' => $clinic,
                'actor_id' => $actor,
                'operation' => self::OP_REVERSE,
                'target_hash' => $targetHash,
                'request_key' => $onceKey,
                'input_hash' => $inputHash,
                'expected_revision' => $revision,
                'created_at' => $now,
            ])) {
                throw new FinanceSettlementConflict('TRANSFER_ALREADY_REVERSED', 409);
            }
            $claimId = (int) $this->db->insertID();

            $notes = mb_substr("Reversal of TRF-{$originalId}: {$reason}", 0, 1000);
            if (!$this->db->table('finance_liquidity_transfers')->insert([
                'clinic_id' => $clinic,
                'from_account' => $leg['from_account'],
                'to_account' => $leg['to_account'],
                'amount' => $leg['amount'],
                'transfer_date' => $today,
                'transfer_type' => $leg['transfer_type'],
                'notes' => $notes,
                'related_finance_id' => null,
                'created_by' => $actor,
                'created_at' => $now,
                'updated_at' => $now,
            ])) {
                throw new \RuntimeException('Unable to insert compensating transfer.');
            }
            $compensatingId = (int) $this->db->insertID();

            $result = [
                'id' => $compensatingId,
                'operation' => self::OP_REVERSE,
                'original_transfer_id' => $originalId,
                'original_transfer_date' => $originalDate,
                'from_account' => $leg['from_account'],
                'to_account' => $leg['to_account'],
                'amount' => $leg['amount'],
                'amount_cents' => $leg['amount_cents'],
                'transfer_date' => $today,
                'transfer_type' => $leg['transfer_type'],
                'booked_currency' => $originalUnit,
                'reason' => $reason,
                'recorded_at' => $recordedAt,
                'request_key' => $onceKey,
                'client_request_key' => $clientKey,
            ];
            $resultJson = json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $meta = $result + [
                'compensating_transfer_id' => $compensatingId,
                'input_hash' => $inputHash,
                'audit_context' => ['channel' => 'web', 'at' => $recordedAt],
            ];
            if (!$this->db->table('activity_logs')->insert([
                'clinic_id' => $clinic,
                'user_id' => $actor,
                'action' => self::OP_REVERSE,
                'entity_type' => self::ENTITY_TYPE,
                'entity_id' => $compensatingId,
                'description' => self::OP_REVERSE,
                'metadata' => json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'ip_address' => $this->requestIp(),
                'created_at' => $now,
                'updated_at' => $now,
            ])) {
                throw new \RuntimeException('Unable to record transfer reversal audit log.');
            }

            if (!$this->db->table('finance_settlement_requests')->insert([
                'clinic_id' => $clinic,
                'actor_id' => $actor,
                'operation' => self::OP_COMPENSATION,
                'target_hash' => $targetHash,
                'request_key' => self::compensatingKey($clinic, $compensatingId),
                'input_hash' => $inputHash,
                'expected_revision' => $revision,
                'result_json' => $resultJson,
                'terms_hash' => hash('sha256', $resultJson),
                'created_at' => $now,
                'completed_at' => $now,
            ])) {
                throw new \RuntimeException('Unable to record durable compensating transfer identity.');
            }

            if (!$this->db->table('finance_settlement_requests')
                ->where(['id' => $claimId, 'clinic_id' => $clinic])
                ->update([
                    'result_json' => $resultJson,
                    'terms_hash' => hash('sha256', $resultJson),
                    'completed_at' => $now,
                ]) || !$this->db->transStatus() || !$this->db->transCommit()) {
                throw new \RuntimeException('Unable to finalize transfer reversal.');
            }

            return $result + ['replayed' => false];
        } catch (\Throwable $e) {
            if ($this->db->transDepth > 0) {
                $this->db->transRollback();
            }
            throw $e;
        }
    }

    private function lockClinicAndAuthorize(int $clinic, int $actor, string $action): void
    {
        $clinicRow = $this->db->query('SELECT id, status FROM clinics WHERE id = ? FOR UPDATE', [$clinic])->getRowArray();
        if (!$clinicRow || ($clinicRow['status'] ?? '') !== 'active') {
            throw new FinanceSettlementConflict('TRANSFER_UNAUTHORIZED', 403);
        }
        SchedulingAuthorityLocks::acquire($this->db, $clinic, [$actor]);
        $this->assertAuthorized($clinic, $actor, $action);
    }

    private function lockedCurrency(int $clinic): string
    {
        try {
            $unit = (new FinanceBookedCurrency($this->db))->current($clinic);
        } catch (\DomainException) {
            throw new FinanceSettlementConflict('TRANSFER_CURRENCY_UNAVAILABLE', 409);
        }
        if (!in_array($unit, self::SUPPORTED_CURRENCIES, true)) {
            throw new FinanceSettlementConflict('TRANSFER_CURRENCY_UNAVAILABLE', 409);
        }
        return $unit;
    }

    private function lockedToday(int $clinic): string
    {
        $rows = $this->db->query(
            'SELECT setting_key, setting_value FROM settings WHERE clinic_id = ? AND setting_key IN (?, ?, ?) FOR UPDATE',
            [$clinic, 'date_format', 'time_format', 'timezone']
        )->getResultArray();
        try {
            return (new ClinicWorkflowFormatter(array_column($rows, 'setting_value', 'setting_key')))->currentDate();
        } catch (\DomainException) {
            throw new FinanceSettlementConflict('TRANSFER_DATE_INVALID', 409);
        }
    }

    private function assertAuthorized(int $clinic, int $actor, string $action): void
    {
        if ((int) session('active_clinic_id') !== $clinic || (int) session('user_id') !== $actor
            || session('is_impersonating') || session('global_mode')) {
            throw new FinanceSettlementConflict('TRANSFER_UNAUTHORIZED', 403);
        }
        $access = new PermissionService($this->db);
        if (!$access->hasPermission($actor, 'finance', 'view')
            || !$access->hasPermission($actor, 'finance', $action)) {
            throw new FinanceSettlementConflict('TRANSFER_UNAUTHORIZED', 403);
        }
        $subscription = (new \App\Models\ClinicSubscriptionModel($this->db))
            ->withoutTenantScope()
            ->lockCurrentSubscription($clinic);
        if (!\App\Models\ClinicSubscriptionModel::evaluateStanding($subscription)['is_valid']) {
            throw new FinanceSettlementConflict('TRANSFER_SUBSCRIPTION_INACTIVE', 403);
        }
    }

    private function requestIp(): ?string
    {
        try {
            $ip = service('request')->getIPAddress();
            return (!is_string($ip) || $ip === '' || $ip === '0.0.0.0') ? null : $ip;
        } catch (\Throwable) {
            return null;
        }
    }
}
