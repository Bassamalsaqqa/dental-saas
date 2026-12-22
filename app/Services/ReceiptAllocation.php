<?php
namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use App\Services\InvoiceCorrectionMoney as Money;

/** Same-day standalone receipts. Links never post cash. Only an actual void reverses it. */
final class ReceiptAllocation
{
    public const TABLE = 'finance_receipt_links';

    public function __construct(private BaseConnection $db) {}

    /** Append only a proven reversal of the same clinic's direct receipt, using the f/fp ledger aliases. */
    public static function includeVoids(BaseConnection $db, \CodeIgniter\Database\BaseBuilder $query): void
    {
        if (!$db->tableExists(self::TABLE)) return;
        $links = $db->escapeIdentifiers($db->prefixTable(self::TABLE));
        $query->orGroupStart()->where('f.transaction_type', 'payment')->where('fp.type','void')
            ->where("EXISTS (SELECT 1 FROM {$links} l WHERE l.clinic_id=fp.clinic_id
                AND l.receipt_id=fp.finance_id AND l.operation='void' AND l.void_payment_id=fp.id
                AND l.amount_base=fp.amount AND BINARY l.currency=BINARY fp.currency)", null, false)->groupEnd();
    }

    public static function history(BaseConnection $db, int $clinic, int $id, bool $lock = false): array
    {
        if (!$db->tableExists(self::TABLE)) return [];
        $sql = $db->table(self::TABLE)->where('clinic_id', $clinic)
            ->groupStart()->where('receipt_id', $id)->orWhere('invoice_id', $id)->groupEnd()
            ->orderBy('id')->getCompiledSelect();
        return $db->query($sql . ($lock ? ' FOR UPDATE' : ''))->getResultArray();
    }

    /** Keep display references out of the locked revision snapshot. */
    public static function displayHistory(BaseConnection $db, int $clinic, int $id): array
    {
        $rows = self::history($db, $clinic, $id);
        if (!$rows) return [];
        $ids = array_unique(array_filter([...array_column($rows, 'invoice_id'), ...array_column($rows, 'receipt_id')]));
        $records = $db->table('finances')->select('id,transaction_id')->where('clinic_id', $clinic)
            ->whereIn('id', $ids)->get()->getResultArray();
        $numbers = array_column($records, 'transaction_id', 'id');
        foreach ($rows as &$row) {
            $row['invoice_number'] = $numbers[$row['invoice_id']] ?? null;
            $row['receipt_number'] = $numbers[$row['receipt_id']] ?? null;
        }
        return $rows;
    }

    private static function eligibleReceipt(array $receipt, string $date): bool
    {
        $patient = (int)$receipt['patient_id'];
        if (!$patient || $receipt['transaction_type'] !== 'payment' || $receipt['payment_status'] !== 'paid'
            || $receipt['paid_date'] !== $date || $receipt['transaction_date'] !== $date
            || !empty($receipt['examination_id']) || !empty($receipt['source_entity_type'])
            || !in_array($receipt['payment_method'], ['cash','card','bank_transfer'], true)
            || !(new FinanceTreasuryService())->isCompatibleLiquidityAccount($receipt['payment_method'], 'in', (string)$receipt['liquidity_account'], 'payment')
            || !preg_match('/^1(?:\.0+)?$/D', (string)$receipt['exchange_rate'])) return false;

        $total = Money::nonNegative($receipt['total_amount']);
        if (!$total || Money::cents($receipt['amount_paid']) !== $total || Money::cents($receipt['amount_original']) !== $total
            || Money::cents($receipt['amount']) !== $total || Money::cents($receipt['balance_due']) !== 0
            || Money::cents($receipt['tax_amount'] ?? 0) || Money::cents($receipt['discount_amount'] ?? 0)) return false;
        return true;
    }

    /** Advisory only. Confirmation independently rechecks all dependencies under lock. */
    public function canOffer(int $clinic, array $receipt, string $date): bool
    {
        if ((int)$receipt['clinic_id'] !== $clinic || !self::eligibleReceipt($receipt, $date)) return false;
        $scope = ['clinic_id'=>$clinic, 'finance_id'=>$receipt['id']];
        foreach (['provider_payouts', 'finance_payments'] as $table) {
            if ($this->db->table($table)->where($scope)->limit(1)->get()->getRowArray()) return false;
        }
        return !$this->db->table('finances')->where(['clinic_id'=>$clinic, 'patient_id'=>$receipt['patient_id'],
            'transaction_type'=>'refund'])->where('payment_status !=','cancelled')->limit(1)->get()->getRowArray();
    }

    public static function funds(int $total, array $history): array
    {
        $free = $total;
        $linked = [];
        $void = false;
        foreach ($history as $leg) {
            $amount = Money::cents($leg['amount_base']);
            $id = (int) $leg['invoice_id'];
            if ($void || !$amount) throw new \DomainException();
            if ($leg['operation'] === 'void') {
                if ($id || $amount !== $total || $free !== $total) throw new \DomainException();
                $void = true;
            } else {
                $linked[$id] = Money::sum($linked[$id] ?? 0, $amount);
                if ($id <= 0 || $linked[$id] < 0) throw new \DomainException();
            }
            $free = Money::sum($free, -$amount);
            if ($free < 0 || $free > $total) throw new \DomainException();
        }
        return compact('free', 'linked', 'void');
    }

    /** A preview and its confirmation both start with a fresh ordered lock set. */
    public function execute(int $clinic, int $actor, int $source, array $input, ?string $revision = null): array
    {
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        $key = $input['key'] ?? '';
        $operation = $input['operation'] ?? '';
        if ($clinic < 1 || $actor < 1 || $source < 1 || !preg_match('/[^\s\p{C}]/u', $reason) || mb_strlen($reason) > 240
            || !is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key)
            || !in_array($operation, ['apply','move','void'], true)
            || !$this->db->tableExists(self::TABLE)) throw new \DomainException();

        $legs = [];
        if ($operation !== 'void') {
            $target = self::id($input['target'] ?? null);
            $amount = self::amount($input['amount'] ?? null);
            if ($operation === 'move') {
                $from = self::id($input['from'] ?? null);
                if ($from === $target) throw new \DomainException();
                $legs[$from] = -$amount;
            }
            $legs[$target] = $amount;
            if ($operation === 'apply' && ($input['second'] ?? '') !== '') {
                $second = self::id($input['second']);
                if ($target === $second) throw new \DomainException();
                $legs[$second] = self::amount($input['split'] ?? null);
            } elseif (($input['split'] ?? '') !== '') throw new \DomainException();
        }
        if (isset($legs[$source]) || $this->db->transDepth || !$this->db->transBegin()) throw new \DomainException();
        try {
            // Membership and role writers take the clinic mutex first. Never authorize
            // this new operation from stale page permissions or impersonation.
            $this->db->query('SELECT id FROM clinics WHERE id=? FOR UPDATE', [$clinic]);
            SchedulingAuthorityLocks::acquire($this->db, $clinic, [$actor]);
            $access = new PermissionService($this->db);
            if ((int)session('active_clinic_id') !== $clinic || (int)session('user_id') !== $actor
                || session('is_impersonating') || session('global_mode')
                || !$access->hasPermission($actor,'finance','view') || !$access->hasPermission($actor,'finance','edit')
                || !(new PlanGuard($this->db))->assertSubscriptionActive($clinic)['allowed']) {
                throw new \DomainException();
            }
            $snapshot = (new FinanceSettlementRequestService($this->db))->receiptSnapshot($clinic, [$source, ...array_keys($legs)]);
            $hash = hash('sha256', json_encode([$actor,$source,$operation,$reason,$legs,$revision], JSON_THROW_ON_ERROR));
            $previous = $this->db->table(self::TABLE)->where(['clinic_id'=>$clinic,'request_key'=>$key])->getCompiledSelect();
            $prior = $this->db->query($previous.' ORDER BY leg FOR UPDATE')->getRowArray();
            if ($prior) {
                if ($revision === null || !hash_equals($prior['input_hash'], $hash)) throw new \DomainException();
                $this->db->transRollback();
                return ['replayed'=>true, 'id'=>(int)$prior['id']];
            }
            $date = ClinicWorkflowFormatter::forClinic($this->db, $clinic)->currentDate();
            $receipt = $snapshot['parents'][$source];
            $patient = (int)$receipt['patient_id'];
            $unit = $receipt['currency'];
            if (!self::eligibleReceipt($receipt, $date)) throw new \DomainException();
            $total = Money::nonNegative($receipt['total_amount']);
            $patientSql = $this->db->table('patients')->where(['clinic_id'=>$clinic,'id'=>$patient])->getCompiledSelect();
            $person = $this->db->query($patientSql.' FOR UPDATE')->getRowArray();
            if (!$person || !empty($person['deleted_at'])) throw new \DomainException();
            // A separately posted patient refund cannot be attributed to any
            // single receipt. Do not spend or void ambiguous funds.
            $refund = $this->db->table('finances')->where(['clinic_id'=>$clinic,'patient_id'=>$patient,
                'transaction_type'=>'refund'])->where('payment_status !=','cancelled')->limit(1)->getCompiledSelect();
            if ($this->db->query($refund.' FOR UPDATE')->getRowArray()) throw new \DomainException();
            $identity = [$person['patient_id'],$person['first_name'],$person['last_name']];
            $current = hash('sha256', json_encode([$snapshot['revision'],$identity,$date,$actor,$clinic,$key,$source,$operation,$legs,$reason], JSON_THROW_ON_ERROR));
            if ($revision !== null && !hash_equals($current, $revision)) throw new \DomainException();

            $state = self::funds($total, self::history($this->db, $clinic, $source, true));
            if ($state['void'] || array_sum($legs) > $state['free']
                || ($operation === 'void' && $state['free'] !== $total)) throw new \DomainException();
            $changes = [];
            foreach ($snapshot['state'] as $entry) {
                $row = $entry['parent'];
                $id = (int)$row['id'];
                if ((int)$row['patient_id'] !== $patient || $entry['payouts']
                    || array_filter(array_diff_key($entry['corrections'], ['receipt_links'=>true]))
                    || $row['currency'] !== $unit || $row['transaction_date'] > $date || !$row['transaction_date']) throw new \DomainException();
                (new FinanceBookedCurrency($this->db))->requireCompatible($clinic, $id, $unit);
                if ($id === $source) {
                    if ($entry['payments']) throw new \DomainException();
                    continue;
                }
                if ($row['transaction_type'] !== 'invoice' || $row['payment_status'] === 'cancelled'
                    || ($legs[$id] < 0 && ($state['linked'][$id] ?? 0) < -$legs[$id])) throw new \DomainException();
                $position = (new InvoiceCorrectionService($this->db))->position($clinic, $id, true);
                $before = $position['outstanding_cents'];
                $after = $before - $legs[$id];
                if ($position['legacy_unproven_cash'] || $position['patient_credit_cents'] || $after < 0
                    || $after > $position['gross_cents'] || Money::cents($row['balance_due']) !== $before
                    || Money::cents($row['amount_paid']) !== $position['ledger_settled_cents']) throw new \DomainException();
                $changes[$id] = ['number'=>$row['transaction_id'],'before'=>Money::decimal($before),'after'=>Money::decimal($after)];
            }
            $available = Money::decimal($operation === 'void' ? 0 : $state['free'] - array_sum($legs));
            $preview = compact('identity','current','changes','available','unit','operation','reason') +
                ['amount'=>Money::decimal($operation === 'void' ? $total : array_sum(array_filter($legs, fn($v) => $v > 0))), 'number'=>$receipt['transaction_id']];
            if ($revision === null) {
                $this->db->transRollback();
                return $preview;
            }
            $now = date('Y-m-d H:i:s');
            $paymentId = null;
            if ($operation === 'void') {
                $legs = [0=>$total];
                $payment = array_intersect_key($receipt, array_flip(['clinic_id','amount','currency','amount_original','exchange_rate','payment_method','liquidity_account']));
                if (!$this->db->table('finance_payments')->insert($payment + ['finance_id'=>$source,'type'=>'void',
                    'payment_date'=>$date,'notes'=>$reason,'created_by'=>$actor,'created_at'=>$now,'updated_at'=>$now])) throw new \RuntimeException();
                $paymentId = $this->db->insertID();
            }
            $leg = 0;
            foreach ($legs as $id=>$amount) {
                if (!$this->db->table(self::TABLE)->insert(['clinic_id'=>$clinic,'receipt_id'=>$source,'invoice_id'=>$id ?: null,
                    'void_payment_id'=>$paymentId,'actor_id'=>$actor,'request_key'=>$key,'input_hash'=>$hash,'leg'=>++$leg,'operation'=>$operation,
                    'amount_base'=>Money::decimal($amount),'currency'=>$unit,'reason'=>$reason,'business_date'=>$date,'created_at'=>$now])) throw new \RuntimeException();
                if ($leg === 1) $result = $this->db->insertID();
                if ($id) {
                    $row = $snapshot['parents'][$id];
                    $balance = $changes[$id]['after'];
                    $status = $balance === '0.00' ? 'paid' : (!empty($row['due_date']) && $row['due_date'] < $date ? 'overdue'
                        : (Money::cents($balance) < Money::cents($row['total_amount']) ? 'partial' : 'pending'));
                    if (!$this->db->table('finances')->where(['clinic_id'=>$clinic,'id'=>$id])
                        ->update(['balance_due'=>$balance,'payment_status'=>$status,'updated_at'=>$now])) throw new \RuntimeException();
                }
            }
            $event = $operation === 'void' ? 'void' : 'receipt_'.$operation;
            $meta = ['audit_context'=>['channel'=>'web','at'=>date(DATE_ATOM)], 'receipt_id'=>$paymentId, 'booked_currency'=>$unit, 'source_finance_id'=>$source,
                'link_id'=>$result, 'reason'=>$reason, 'balances'=>$changes, 'amount'=>Money::decimal($operation === 'void' ? $total : array_sum(array_filter($legs, fn($v)=>$v>0)))];
            if (!$this->db->table('activity_logs')->insert(['clinic_id'=>$clinic,'user_id'=>$actor,'action'=>$event,
                'entity_type'=>'finance','entity_id'=>$source,'description'=>$event,'metadata'=>json_encode($meta, JSON_THROW_ON_ERROR),
                'ip_address'=>service('request')->getIPAddress() === '0.0.0.0' ? null : service('request')->getIPAddress(),'created_at'=>$now,'updated_at'=>$now])
                || !$this->db->transStatus() || !$this->db->transCommit()) throw new \RuntimeException();
            return ['id'=>$result,'replayed'=>false];
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    private static function id(mixed $value): int
    {
        if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,9}$/D', $value)) throw new \DomainException();
        return (int)$value;
    }

    private static function amount(mixed $value): int
    {
        if (is_string($value)) $value = strtr(trim($value),
            array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹٫'), str_split('01234567890123456789.')));
        if (!is_string($value) || !preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/D', $value)) throw new \DomainException();
        $amount = Money::nonNegative($value);
        if (!$amount) throw new \DomainException();
        return $amount;
    }
}
