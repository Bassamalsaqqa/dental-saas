<?php
declare(strict_types=1);

namespace App\Services;

use App\Libraries\StudioContext;
use App\Services\InvoiceCorrectionMoney as Money;
use CodeIgniter\Database\BaseConnection;

/** An expense correction restates a posting. It never records a vendor refund. */
final class ExpenseCorrection
{
    public const METHODS = ['cash','bank_transfer','card','check','insurance','other'];

    public function __construct(private BaseConnection $db) {}

    /** The ledger retains both legs. Neither is a new cash movement. Aliases f and fp. */
    public static function effectiveSql(BaseConnection $db): string
    {
        if (!$db->fieldExists('related_payment_id', 'finance_payments')) return '1=1';
        $table = $db->escapeIdentifiers($db->prefixTable('finance_payments'));
        $audit = $db->escapeIdentifiers($db->prefixTable('activity_logs'));
        return "(f.transaction_type <> 'expense' OR NOT EXISTS (
            SELECT 1 FROM $table v JOIN $table original
            ON original.clinic_id=v.clinic_id AND original.finance_id=v.finance_id
                AND original.id=v.related_payment_id AND original.type='payment'
            WHERE v.clinic_id=fp.clinic_id AND v.finance_id=fp.finance_id AND v.type='void'
                AND v.amount=original.amount AND v.payment_date=original.payment_date
                AND v.payment_method=original.payment_method AND v.liquidity_account=original.liquidity_account
                AND fp.id IN (v.id,original.id)
                AND EXISTS (SELECT 1 FROM $audit proof WHERE proof.clinic_id=v.clinic_id
                    AND proof.entity_type='finance' AND proof.entity_id=v.finance_id
                    AND proof.action='void' AND proof.description='expense_correction'
                    AND JSON_EXTRACT(IF(JSON_VALID(proof.metadata),proof.metadata,'{}'),'$.receipt_id')=v.id)))";
    }

    /** Presentation only. Keep the document's stored terms for legacy records and write revisions. */
    public function withSettlementSources(int $clinic, array $rows): array
    {
        $expenses = array_filter($rows, static fn($r) => ($r['transaction_type'] ?? '') === 'expense'
            && (int)($r['clinic_id'] ?? $clinic) === $clinic && ($r['source_entity_type'] ?? '') !== 'inventory_usage');
        if (!$expenses) return $rows;

        $sources = [];
        foreach (array_chunk(array_unique(array_column($expenses, 'id')), 100) as $ids) {
            $postings = $this->db->table('finance_payments fp')->distinct()
                ->select('fp.finance_id, fp.type, fp.payment_method, fp.liquidity_account')
                ->select(self::effectiveSql($this->db).' AS effective', false)
                ->join('finances f', 'f.clinic_id=fp.clinic_id AND f.id=fp.finance_id')
                ->where('fp.clinic_id', $clinic)->where('f.transaction_type', 'expense')
                ->whereIn('fp.finance_id', $ids)->get()->getResultArray();
            foreach ($postings as $posting) {
                $id = $posting['finance_id'];
                $sources[$id] ??= [];
                if (!$posting['effective']) continue;
                if ($posting['type'] !== 'payment') {
                    $sources[$id]['uncertain'] = true;
                    continue;
                }
                $sources[$id]['method'][$posting['payment_method'] ?: 'unknown'] = true;
                $sources[$id]['account'][$posting['liquidity_account'] ?: 'unknown'] = true;
            }
        }
        foreach ($expenses as $key=>$row) {
            $source = $sources[$row['id']] ?? null;
            if ($source === null && !FinanceSettlementService::openWithoutReceipts($row)) continue;
            foreach (['method','account'] as $field) {
                $values = $source[$field] ?? [];
                $rows[$key]['settlement_'.$field] = !empty($source['uncertain']) || isset($values['unknown'])
                    ? 'unknown' : (count($values) > 1 ? 'multiple_'.$field.'s' : (array_key_first($values) ?? 'no_payment'));
            }
        }
        return $rows;
    }

    public static function candidates(array $payments): array
    {
        $active = [];
        $used = [];
        foreach ($payments as $p) {
            if ($p['type']==='payment') $active[$p['id']] = $p;
            elseif ($p['type']==='void' && !empty($p['related_payment_id'])) $used[$p['related_payment_id']] = true;
            else return []; // No attribution of refunds, adjustments or legacy reversals by guesswork.
        }
        return array_diff_key($active, $used);
    }

    public function allowed(int $clinic, int $actor, array $doc): bool
    {
        if ((int)$doc['clinic_id']!==$clinic || $doc['transaction_type'] !== 'expense' || !empty($doc['deleted_at'])
            || $doc['payment_status']==='cancelled' || ($doc['source_entity_type'] ?? '')==='inventory_usage'
            || !(new BookingEvidence($this->db))->authorized($clinic,$actor)) return false;
        $access = new PermissionService($this->db);
        return $access->permitsExpense($actor,$doc['expense_category'])
            && $access->permitsExpense($actor,$doc['expense_category'],'edit');
    }

    public function history(int $clinicId, int $id): array
    {
        $history = [];
        foreach ($this->db->table('activity_logs')->select('created_at,metadata')->where([
            'clinic_id'=>$clinicId,'entity_type'=>'finance','entity_id'=>$id,'action'=>'void',
            'description'=>'expense_correction'])->orderBy('id','DESC')->get()->getResultArray() as $event) {
            $proof = json_decode((string)$event['metadata'],true);
            if (isset($proof['expense_request'],$proof['reason'],$proof['previous'])) {
                $history[] = $proof + ['at'=>$event['created_at']];
            }
        }
        return $history;
    }

    /** Confirmation accepts only the server-side preview. Repeat every check under the same locks. */
    public function review(int $clinic, int $actor, int $id, array $input, ?string $revision = null): array
    {
        return ClinicalWriteTransaction::run($this->db, function () use ($clinic,$actor,$id,$input,$revision) {
            $guard = new TreasuryWriteGuard($this->db);
            $guard->lockClinicAndAuthorize($clinic,$actor,'edit',true);
            $today = $guard->lockedNow($clinic)->format('Y-m-d');
            $read = function (string $table, array $where) {
                $sql = $this->db->table($table)->where($where)->orderBy('id')->getCompiledSelect();
                return $this->db->query($sql.' FOR UPDATE')->getResultArray();
            };
            $doc = $read('finances',['clinic_id'=>$clinic,'id'=>$id])[0] ?? null;
            if (!$doc || !$this->allowed($clinic,$actor,$doc)
                || (new MoneyTrailService($this->db))->documentNeedsReview($doc,true)) throw new \DomainException();
            $reason = trim($input['reason']);
            if (!$reason || mb_strlen($reason)>300 || !in_array($input['operation'],['replace','reverse'],true)) throw new \DomainException();
            $context = [$clinic,$actor,$id,StudioContext::marker(),$input];
            $request = hash('sha256',json_encode([$context,$revision],JSON_THROW_ON_ERROR));
            $events = $read('activity_logs',['clinic_id'=>$clinic,'entity_type'=>'finance','entity_id'=>$id]);
            if ($revision !== null) {
                foreach ($events as $event) {
                    $meta = json_decode((string)$event['metadata'],true);
                    if ($event['action']==='void' && (int)$event['user_id']===$actor
                        && ($meta['expense_request'] ?? null)===$request) return ['replayed'=>true];
                }
            }
            $rows = $read('finance_payments',['clinic_id'=>$clinic,'finance_id'=>$id]);
            $active = self::candidates($rows);
            $old = $active[$input['receipt']] ?? null;
            if (!$old || !(new FinanceTreasuryService())->isValidLiquidityAccount($old['liquidity_account'])
                || !in_array($old['payment_method'],self::METHODS,true)) throw new \DomainException();
            $unit = (new FinanceBookedCurrency($this->db))->requireCompatible($clinic,$id);
            $state = (new FinanceSettlementService($this->db))->getLockedSettlementState($clinic,$doc);
            $paid = Money::cents($state['ledger_settled']);
            $due = Money::cents($state['remaining_base']);
            if ($paid!==Money::cents($doc['amount_paid']) || $due!==Money::cents($doc['balance_due'])
                || $paid!==array_sum(array_map(fn($p)=>Money::cents($p['amount']),$active))) throw new \DomainException();
            $fields = ['payment_method','liquidity_account','payment_date','amount','currency','amount_original','exchange_rate'];
            $before = array_intersect_key($old,array_flip($fields));
            $after = null;
            $prior = Money::nonNegative($old['amount']);
            if (!$prior || empty($old['created_by']) || !ClinicSchedulingSettings::validDate($old['payment_date'])) throw new \DomainException();
            $amount = 0;
            if ($input['operation']==='replace') {
                $amount = Money::nonNegative($input['amount']);
                if (!$amount || $amount>$due+$prior || !in_array($input['method'],self::METHODS,true)
                    || !(new FinanceTreasuryService())->isValidLiquidityAccount($input['account'])
                    || !ClinicSchedulingSettings::validDate($input['day']) || $input['day']>$today) throw new \DomainException();
                $after = array_replace($before,['payment_method'=>$input['method'],'liquidity_account'=>$input['account'],
                    'payment_date'=>$input['day'],'amount'=>Money::decimal($amount)]);
                if ($amount!==$prior) {
                    if (($old['currency'] ?? null)!==$unit || (float)$old['exchange_rate']!==1.0
                        || Money::cents($old['amount_original'])!==$prior) throw new \DomainException();
                    $after['amount_original']=$after['amount'];
                }
                if ($before==$after) throw new \DomainException();
            }
            FinancePeriod::requireOpen($this->db,$clinic,$today,$doc['transaction_date'],$old['payment_date'],$after['payment_date'] ?? $today);
            $collector = ReceiptReplacement::collectors($this->db,$clinic,[$id],true)[$id][$old['id']]
                ?? (int)$old['created_by'];
            if ($collector<1) throw new \DomainException();
            $hash = hash('sha256',json_encode([$context,$doc,$rows,$events,$unit,$today,$collector],JSON_THROW_ON_ERROR));
            $remaining = Money::decimal($due+$prior-$amount);
            $plan = compact('input','before','after','remaining','unit','due','collector') + ['revision'=>$hash];
            if ($revision===null) return $plan;
            if (!hash_equals($hash,$revision)) throw new \DomainException();

            $stamp = date('Y-m-d H:i:s');
            $audit = ['collection_operator'=>$collector,'expense_request'=>$request,'original_id'=>(int)$old['id'],'reason'=>$reason,
                'previous'=>$before,'replacement'=>$after,'booked_currency'=>$unit,
                'visit'=>session('is_impersonating')===true ? \App\Libraries\ImpersonationVisit::permissionScope() : null];
            $this->post($doc,$active,$old,$before,$after,$audit,$actor,$today,$stamp,$remaining,$paid-$prior+$amount);
            (new FinanceBookedCurrency($this->db))->requireCompatible($clinic,$id,$unit);
            return $plan;
        },true);
    }

    /** Append both legs before changing the cached bill position. The caller holds the clinic and bill locks. */
    private function post(array $doc, array $active, array $old, array $before, ?array $after, array $audit,
        int $actor, string $today, string $stamp, string $remaining, int $paid): void
    {
        $clinic = (int)$doc['clinic_id'];
        $id = (int)$doc['id'];
        unset($active[$old['id']]);
        foreach (['void'=>$before,'payment'=>$after] as $type=>$terms) {
            if (!$terms) continue;
            $posting = $terms + ['clinic_id'=>$clinic,'finance_id'=>$id,'created_by'=>$actor,'type'=>$type,
                'related_payment_id'=>$type==='void' ? $old['id'] : null,'created_at'=>$stamp,'updated_at'=>$stamp];
            if (!$this->db->table('finance_payments')->insert($posting)) throw new \RuntimeException();
            $pid = (int)$this->db->insertID();
            if ($type==='payment') $active[$pid]=$posting;
            else $audit['void_id']=$pid;
            if (!$this->db->table('activity_logs')->insert(['clinic_id'=>$clinic,'user_id'=>$actor,
                'entity_type'=>'finance','entity_id'=>$id,'action'=>$type,'description'=>'expense_correction',
                'ip_address'=>(new TreasuryWriteGuard($this->db))->requestIp(),'created_at'=>$stamp,'updated_at'=>$stamp,
                'metadata'=>json_encode($audit+['receipt_id'=>$pid],JSON_THROW_ON_ERROR)])) throw new \RuntimeException();
        }
        $status = $remaining==='0.00' ? 'paid' : (!empty($doc['due_date']) && $doc['due_date']<$today
            ? 'overdue' : ($active ? 'partial' : 'pending'));
        $changes = ['amount_paid'=>Money::decimal($paid),'balance_due'=>$remaining,
            'paid_date'=>$status==='paid' ? max(array_column($active,'payment_date')) : null,
            'payment_status'=>$status,'updated_at'=>$stamp];
        if (count($active)===1) $changes['payment_method']=reset($active)['payment_method'];
        if (!$this->db->table('finances')->where(['clinic_id'=>$clinic,'id'=>$id])->update($changes)) throw new \RuntimeException();
    }
}
