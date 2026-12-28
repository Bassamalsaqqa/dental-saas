<?php

namespace App\Services;
use CodeIgniter\Database\BaseConnection;
/** Operation identities only. Existing settlement writers own all monetary calculations. */
class FinanceSettlementRequestService  {
    private bool $schemaChecked=false;
    public const OPERATIONS=['correct_payment','payment','refund','void','close_balance','mark_paid','bulk_settle','provider_payment','provider_mark_paid','update'];
    public function __construct(private BaseConnection $db) {
    }
    private function table(string $name):string {
        return $this->db->escapeIdentifiers($this->db->prefixTable($name));
    }
    public function requireSchema():void  {
        if($this->schemaChecked)return;
        $requiredTables = array_map(
            fn (string $name): string => $this->db->prefixTable($name),
            ['finance_settlement_requests', 'finances', 'finance_payments', 'provider_payouts', 'provider_payout_payments', 'activity_logs']
        );
        $table = $requiredTables[0];
        $placeholders = implode(',', array_fill(0, count($requiredTables), '?'));
        $engineRows = $this->db->query(
            "SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ({$placeholders})",
            $requiredTables
        )->getResultArray();
        $engines = [];
        foreach ($engineRows as $row) {
            $name = (string) ($row['TABLE_NAME'] ?? '');
            if ($name === '' || array_key_exists($name, $engines)) {
                throw new FinanceSettlementConflict('SETTLEMENT_SCHEMA_REQUIRED', 503);
            }
            $engines[$name] = strtoupper((string) ($row['ENGINE'] ?? ''));
        }
        foreach ($requiredTables as $required) {
            if (($engines[$required] ?? '') !== 'INNODB') {
                throw new FinanceSettlementConflict('SETTLEMENT_SCHEMA_REQUIRED', 503);
            }
        }
        $fields=$this->db->query('SELECT COLUMN_NAME,IS_NULLABLE,COLUMN_TYPE,CHARACTER_MAXIMUM_LENGTH,EXTRA,COLUMN_KEY FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',[$table])->getResultArray();
        $map=array_column($fields,'IS_NULLABLE','COLUMN_NAME');
        foreach(['id','clinic_id','actor_id','operation','target_hash','request_key','input_hash','expected_revision','created_at'] as $field)if(($map[$field]??'')!=='NO')throw new FinanceSettlementConflict('SETTLEMENT_SCHEMA_REQUIRED',503);
        foreach(['result_json','terms_hash','completed_at'] as $field)if(!array_key_exists($field,$map))throw new FinanceSettlementConflict('SETTLEMENT_SCHEMA_REQUIRED',503);
        $definitions=array_column($fields,null,'COLUMN_NAME');
        foreach(['clinic_id','actor_id'] as $scope)if(!preg_match('/^int(?:\([0-9]+\))? unsigned$/i',(string)($definitions[$scope]['COLUMN_TYPE']??'')))throw new FinanceSettlementConflict('SETTLEMENT_SCHEMA_REQUIRED',503);
        foreach(['target_hash'=>64,'input_hash'=>64,'expected_revision'=>64,'terms_hash'=>64,'request_key'=>191,'operation'=>32] as $field=>$length) {
            if((int)($definitions[$field]['CHARACTER_MAXIMUM_LENGTH']??0)!==$length)throw new FinanceSettlementConflict('SETTLEMENT_SCHEMA_REQUIRED',503);
        }
        if(!str_starts_with(strtolower($definitions['id']['COLUMN_TYPE']??''),'bigint')||($definitions['id']['COLUMN_KEY']??'')!=='PRI'||!str_contains($definitions['id']['EXTRA']??'','auto_increment')||strtolower($definitions['result_json']['COLUMN_TYPE']??'')!=='longtext')throw new FinanceSettlementConflict('SETTLEMENT_SCHEMA_REQUIRED',503);
        $index=$this->db->query('SELECT COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? ORDER BY SEQ_IN_INDEX',[$table,'uq_settlement_clinic_request'])->getResultArray();
        if(array_column($index,'COLUMN_NAME')!==['clinic_id','request_key']||array_filter($index,static fn($r)=>(int)$r['NON_UNIQUE']!==0||$r['SUB_PART']!==null))throw new FinanceSettlementConflict('SETTLEMENT_SCHEMA_REQUIRED',503);
        $this->schemaChecked=true;
    }
    private function owned():void {
        if((int)$this->db->transDepth!==1||!$this->db->transStatus())throw new \RuntimeException('Settlement guard requires one healthy owner transaction.');
    }
    private function ids(array $ids):array  {
        if(!$ids||count($ids)>500)throw new FinanceSettlementConflict('SETTLEMENT_CONTEXT_REQUIRED');
        foreach($ids as $id)if(!is_scalar($id)||!preg_match('/^[1-9][0-9]*$/D',(string)$id)||(int)$id>2147483647)throw new FinanceSettlementConflict('SETTLEMENT_CONTEXT_REQUIRED');
        $ids=array_values(array_unique(array_map('intval',$ids)));
        sort($ids,SORT_NUMERIC);
        return $ids;
    }
    private function json(mixed $value):string {
        return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);
    }
    private function canonical(array $input, bool $normalizeMoney = true):array  {
        if(!array_is_list($input))ksort($input,SORT_STRING);
        foreach($input as $key=>&$value) {
            if(is_array($value))$value=$this->canonical($value, $normalizeMoney);
            elseif(is_object($value)||is_resource($value))throw new FinanceSettlementConflict('SETTLEMENT_CONTEXT_REQUIRED');
            elseif($normalizeMoney && in_array((string)$key,['amount','amount_original','exchange_rate'],true)&&is_numeric($value)&&is_finite((float)$value))$value=number_format(round((float)$value,$key==='exchange_rate'?6:2),$key==='exchange_rate'?6:2,'.','');
        }
        unset($value);
        return $input;
    }
    /** Only transport fields are excluded. All submitted business fields participate. */
    public function terms(array $input):array  {
        foreach(['request_key','settlement_revision','csrf_test_name','return_to','source_modal'] as $key)unset($input[$key]);
        $csrf=config('Security')->tokenName;
        if($csrf)unset($input[$csrf]);
        return $this->canonical($input);
    }
    private function targetHash(array $ids):string {
        return hash('sha256',$this->json($ids));
    }
    private function prefix(int $clinic,int $actor,string $operation,array $ids):string {
        return 'v1.'.$clinic.'.'.$actor.'.'.$operation.'.'.substr($this->targetHash($ids),0,16).'.';
    }
    /**
     * Read existing single-document acknowledgements without issuing a new key or locking a writer.
     * Use the indexed request prefixes for the actors on this invoice, never a clinic-wide JSON scan.
     */
    public function completedReceipts(int $clinic, int $invoice, array $payments): array
    {
        if (!$payments || !$this->db->tableExists('finance_settlement_requests')) {
            return [];
        }
        $prefixes = [];
        foreach ($payments as $row) {
            $actor = (int) ($row['created_by'] ?? 0);
            $operation = $row['type'] === 'adjustment' ? 'close_balance' : $row['type'];
            if (!$actor || !in_array($operation, ['payment', 'refund', 'void', 'close_balance'], true)) {
                return [];
            }
            $prefixes[$this->prefix($clinic, $actor, $operation, [$invoice])] = true;
            if ($operation === 'void') $prefixes[$this->prefix($clinic, $actor, 'correct_payment', [$invoice])] = true;
        }

        $receipts = [];
        foreach (array_chunk(array_keys($prefixes), 100) as $chunk) {
            $query = $this->db->table('finance_settlement_requests')
                ->select('actor_id, operation, result_json, terms_hash')
                ->where('clinic_id', $clinic)->where('target_hash', $this->targetHash([$invoice]))
                ->where('completed_at IS NOT NULL')->groupStart();
            foreach ($chunk as $prefix) {
                $query->orLike('request_key', $prefix, 'after');
            }
            foreach ($query->groupEnd()->get()->getResultArray() as $record) {
                $json = $record['result_json'];
                if (!is_string($json) || !hash_equals((string) $record['terms_hash'], hash('sha256', $json))) {
                    throw new \DomainException('Unverified payment acknowledgement.');
                }
                $result = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
                if (($result['operation'] ?? null) !== $record['operation'] || ($result['targets'] ?? null) !== [$invoice]
                    || !is_array($result['receipts']['finance'] ?? null)) {
                    throw new \DomainException('Unverified payment context.');
                }
                $correction = $record['operation'] === 'correct_payment';
                if ($correction) {
                    $legs = $result['receipts']['finance'];
                    $outcome = $result['outcome'] ?? [];
                    $expected = isset($outcome['advance_id']) ? ['void'] : ['void','payment'];
                    if (count($legs) !== count($expected) || array_column($legs, 'type') !== $expected
                        || (int) $legs[0]['related_payment_id'] !== ($outcome['original_id'] ?? null)
                        || (int) $legs[0]['id'] !== ($outcome['void_id'] ?? null)
                        || (isset($legs[1]) && (int) $legs[1]['id'] !== ($outcome['payment_id'] ?? null))) {
                        throw new \DomainException('Unverified correction legs.');
                    }
                }
                foreach ($result['receipts']['finance'] as $receipt) {
                    $id = (int) ($receipt['id'] ?? 0);
                    $operation = ($receipt['type'] ?? '') === 'adjustment' ? 'close_balance' : ($receipt['type'] ?? '');
                    if ($id <= 0 || isset($receipts[$id]) || (!$correction && $operation !== $record['operation'])
                        || (int) ($receipt['finance_id'] ?? 0) !== $invoice || (int) ($receipt['clinic_id'] ?? 0) !== $clinic
                        || (int) ($receipt['created_by'] ?? 0) !== (int) $record['actor_id']) {
                        throw new \DomainException('Unverified payment record.');
                    }
                    $receipts[$id] = $receipt;
                }
            }
        }
        return $receipts;
    }

    /** Locks every parent in ascending order before current ledger reads. */
    public function receiptSnapshot(int $clinic, array $ids): array
    {
        $this->requireSchema();
        return $this->snapshot($clinic, 'payment', $this->ids($ids), requireReceiptHistory: true);
    }

    public function correctionReview(int $clinic, int $actor, int $invoice): array
    {
        $this->requireSchema();
        $snapshot = $this->snapshot($clinic, 'correct_payment', [$invoice], $actor, true);
        return [
            'snapshot'=>$snapshot,
            'request_key'=>$this->prefix($clinic, $actor, 'correct_payment', [$invoice]).bin2hex(random_bytes(16)),
            'settlement_revision'=>$snapshot['revision'],
        ];
    }

    private function snapshot(int $clinic,string $operation,array $targets, ?int $actor = null, bool $requireReceiptHistory = false):array  {
        $this->owned();
        $ids=$targets;
        $provider=str_starts_with($operation,'provider_');
        if($provider) {
            $ids=[];
            foreach($targets as $id) {
                $r=$this->db->table('provider_payouts')->where('clinic_id',$clinic)->where('id',$id)->get()->getRowArray();
                if(!$r)throw new FinanceSettlementConflict('SETTLEMENT_NOT_FOUND',404);
                $ids[]=(int)$r['finance_id'];
            }
            $ids=$this->ids($ids);
        }
        $parents=[];
        $state=[];
        $entries=[];
        $receiptIds=['finance'=>[],'provider'=>[]];
        foreach($ids as $id) {
            $r=$this->db->query('SELECT * FROM '.$this->table('finances').' WHERE clinic_id=? AND id=? FOR UPDATE',[$clinic,$id])->getRowArray();
            if(!$r)throw new FinanceSettlementConflict('SETTLEMENT_NOT_FOUND',404);
            if ($actor !== null && !empty($r['expense_category'])) {
                $permissions ??= new PermissionService($this->db);
                if (!$permissions->permitsExpense($actor, $r['expense_category'], 'edit')) {
                    throw new FinanceSettlementConflict('SETTLEMENT_NOT_FOUND',404);
                }
            }
            $parents[$id]=$r;
        }
        foreach($parents as $id=>$parent) {
            $payments=$this->db->query('SELECT * FROM '.$this->table('finance_payments').' WHERE clinic_id=? AND finance_id=? ORDER BY id FOR UPDATE',[$clinic,$id])->getResultArray();
            $payouts=$this->db->query('SELECT * FROM '.$this->table('provider_payouts').' WHERE clinic_id=? AND finance_id=? ORDER BY id FOR UPDATE',[$clinic,$id])->getResultArray();
            $providerPayments=[];
            foreach($payouts as $payout) {
                $pp=$this->db->query('SELECT * FROM '.$this->table('provider_payout_payments').' WHERE clinic_id=? AND provider_payout_id=? ORDER BY id FOR UPDATE',[$clinic,$payout['id']])->getResultArray();
                $providerPayments=array_merge($providerPayments,$pp);
            }
            $correction=[];
            $links = ReceiptAllocation::history($this->db, $clinic, $id, true, $requireReceiptHistory);
            if ($links) $correction['receipt_links'] = $links;
            foreach([['invoice_corrections','finance_id'],['invoice_credit_applications','source_finance_id'],['invoice_credit_applications','target_finance_id']] as [$table,$column])if($this->db->tableExists($table))$correction[$table.'.'.$column]=$this->db->query('SELECT * FROM '.$this->table($table).' WHERE clinic_id=? AND '.$column.'=? ORDER BY id FOR UPDATE',[$clinic,$id])->getResultArray();
            if($this->db->tableExists('invoice_credit_application_reversals')) {
                $applications=[];
                foreach($correction as $name=>$rows)if(str_starts_with($name,'invoice_credit_applications.'))foreach($rows as $application)$applications[(int)$application['id']]=true;
                ksort($applications,SORT_NUMERIC);
                foreach(array_keys($applications) as $applicationId)$correction['reversals.'.$applicationId]=$this->db->query('SELECT * FROM '.$this->table('invoice_credit_application_reversals').' WHERE clinic_id=? AND application_id=? ORDER BY id FOR UPDATE',[$clinic,$applicationId])->getResultArray();
            }
            $entry=['parent'=>$parent,'payments'=>$payments,'payouts'=>$payouts,'provider_payments'=>$providerPayments,'corrections'=>$correction];
            // Keep empty histories out of the historical revision hash, but explicit for receipt writers.
            $state[] = $entry;
            if ($requireReceiptHistory) {
                $entry['corrections']['receipt_links'] = $links;
                $entries[$id] = $entry;
            }
            $receiptIds['finance']=array_merge($receiptIds['finance'],array_map('intval',array_column($payments,'id')));
            $receiptIds['provider']=array_merge($receiptIds['provider'],array_map('intval',array_column($providerPayments,'id')));
        }
        if($provider) {
            $found=[];
            foreach($state as $s)foreach($s['payouts'] as $p)if(in_array((int)$p['id'],$targets,true))$found[]=(int)$p['id'];
            sort($found);
            if($found!==$targets)throw new FinanceSettlementConflict('SETTLEMENT_NOT_FOUND',404);
        }
        $snapshot = ['revision'=>hash('sha256',$this->json(['state'=>$state,'base_currency'=>(string)settings()->get('currency','ILS')])),'parents'=>$parents,'state'=>$state,'receipt_ids'=>$receiptIds];
        if ($requireReceiptHistory) $snapshot['entries'] = $entries;
        return $snapshot;
    }
    /**
     * Compare the allocation the operator saw with the locked row before opening a payment.
     * The existing settlement revision remains the write precondition.
     */
    public static function allocationReference(array $row): string
    {
        $values = [];
        foreach (['clinic_id','id','finance_id','patient_id','provider_type','provider_user_id',
                  'provider_name_snapshot','status','provider_share_amount','provider_paid_amount','provider_balance_due'] as $key) {
            $values[] = isset($row[$key]) ? (string) $row[$key] : null;
        }
        $values[] = ProviderCurrencySummary::currency($row['currency'] ?? null);
        return hash('sha256', serialize($values));
    }

    /** Bind a native edit form to the exact persisted parent it displayed. */
    public static function parentVersion(array $parent): string
    {
        $values=[];
        foreach(['id','clinic_id','patient_id','examination_id','transaction_type','amount','amount_original','currency','exchange_rate','discount_amount','tax_amount','tax_percentage','total_amount','amount_paid','balance_due','payment_status','paid_date','due_date','payment_method','liquidity_account','counterparty_name','supplier_id','expense_category','description','service_type','service_details','transaction_date','notes','updated_at'] as $field){
            $values[$field]=isset($parent[$field])?(string)$parent[$field]:null;
        }
        return hash('sha256',json_encode($values,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    }
    /**
     * Look up the exact attempt, even when an unrelated payment has since posted.
     * A missing claim is not a rejected payment. The original key must be reused
     * while that revision can still be posted.
     */
    public function recordedEntry(int $clinic, int $actor, string $operation, int $id, array $attempt): ?int
    {
        $this->requireSchema();
        $key = $attempt['request_key'] ?? '';
        $prefix = $this->prefix($clinic, $actor, $operation, [$id]);
        if (!in_array($operation, ['payment', 'refund'], true) || !str_starts_with($key, $prefix)
            || !preg_match('/^[0-9a-f]{32}$/D', substr($key, strlen($prefix)))) {
            throw new FinanceSettlementConflict('SETTLEMENT_CONTEXT_REQUIRED');
        }
        $row = $this->db->table('finance_settlement_requests')
            ->where('clinic_id', $clinic)->where('request_key', $key)->get()->getRowArray();
        if (!$row) {
            return null;
        }
        $json = $row['result_json'] ?? null;
        if (empty($row['completed_at']) || !is_string($json) || (int) $row['actor_id'] !== $actor
            || $row['operation'] !== $operation || $row['target_hash'] !== $this->targetHash([$id])
            || $row['expected_revision'] !== $attempt['settlement_revision']
            || !hash_equals((string) $row['terms_hash'], hash('sha256', $json))) {
            throw new FinanceSettlementConflict('SETTLEMENT_RECONCILIATION_REQUIRED');
        }
        $result = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $rows = $result['receipts']['finance'] ?? null;
        if (($result['targets'] ?? null) !== [$id] || ($result['operation'] ?? null) !== $operation || !is_array($rows)) {
            throw new FinanceSettlementConflict('SETTLEMENT_RECONCILIATION_REQUIRED');
        }
        if ($operation === 'payment' && !$rows && ($result['outcome']['already_paid'] ?? null) === true) {
            return 0;
        }
        $receipt = $rows[0] ?? [];
        if (count($rows) !== 1 || (int) ($receipt['id'] ?? 0) <= 0 || (int) ($receipt['finance_id'] ?? 0) !== $id
            || (int) ($receipt['clinic_id'] ?? 0) !== $clinic || (int) ($receipt['created_by'] ?? 0) !== $actor
            || ($receipt['type'] ?? null) !== $operation) {
            throw new FinanceSettlementConflict('SETTLEMENT_RECONCILIATION_REQUIRED');
        }
        return (int) $receipt['id'];
    }

    /** Order a missing receipt check after any writer still deciding this invoice. */
    public function reconcilePayment(int $clinic, int $actor, int $invoice, array $attempt): ?int
    {
        if ($this->db->transDepth !== 0 || !$this->db->transBegin()) {
            throw new FinanceSettlementConflict('SETTLEMENT_RECONCILIATION_REQUIRED');
        }
        try {
            $parent = $this->db->query('SELECT id FROM '.$this->table('finances')
                .' WHERE clinic_id=? AND id=? FOR UPDATE NOWAIT', [$clinic, $invoice])->getRowArray();
            if (!$parent) throw new FinanceSettlementConflict('SETTLEMENT_RECONCILIATION_REQUIRED');
            $entry = $this->recordedEntry($clinic, $actor, 'payment', $invoice, $attempt);
            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                throw new FinanceSettlementConflict('SETTLEMENT_RECONCILIATION_REQUIRED');
            }
            return $entry;
        } catch (\Throwable $error) {
            $this->db->transRollback();
            throw $error;
        }
    }

    public function issue(int $clinic,int $actor,string $operation,array $targets, ?array $previous = null):array  {
        $this->requireSchema();
        $targets=$this->ids($targets);
        if($clinic<=0||$actor<=0||!in_array($operation,self::OPERATIONS,true)||($operation!=='bulk_settle'&&count($targets)!==1))throw new FinanceSettlementConflict('SETTLEMENT_CONTEXT_REQUIRED');
        if((int)$this->db->transDepth!==0||!$this->db->transBegin())throw new \RuntimeException('Unable to read settlement context.');
        try {
            $snapshot=$this->snapshot($clinic,$operation,$targets,$actor);
            $key = null;
            if ($previous !== null) {
                // The parent lock orders this check against any delayed or in-flight writer.
                $entry = $this->recordedEntry($clinic, $actor, $operation, $targets[0], $previous);
                if ($entry !== null) {
                    throw new FinanceSettlementConflict('SETTLEMENT_RECONCILIATION_REQUIRED');
                }
                if (hash_equals($previous['settlement_revision'], $snapshot['revision'])) {
                    $key = $previous['request_key'];
                } elseif (empty($previous['reviewed'])) {
                    throw new FinanceSettlementConflict('SETTLEMENT_STALE');
                }
            }
            $result = [
                'request_key' => $key ?? $this->prefix($clinic, $actor, $operation, $targets) . bin2hex(random_bytes(16)),
                'settlement_revision' => $snapshot['revision'],
            ];
            // Expose the current existing canonical state, never a second calculator.
            if(count($targets)===1) {
                $parent=array_values($snapshot['parents'])[0];
                $result['parent_version']=self::parentVersion($parent);
                $result['currency']=(string)settings()->get('currency','ILS');
                $result['finance_id']=(int)$parent['id'];
                $result['transaction_id']=$parent['transaction_id'];
                if(str_starts_with($operation,'provider_')) {
                    $state = $snapshot['state'][0];
                    foreach ($state['payouts'] as $payout) {
                        if ((int) $payout['id'] !== $targets[0]) continue;
                        $receipts = array_filter($state['provider_payments'],
                            static fn(array $row): bool => (int) $row['provider_payout_id'] === $targets[0]);
                        try {
                            $position = FinanceMutationService::providerPosition($payout, $receipts);
                        } catch (\DomainException) {
                            throw new FinanceSettlementConflict('SETTLEMENT_RECONCILIATION_REQUIRED');
                        }
                        $result['facts'] = array_map(static fn(float $value): string =>
                            number_format($value, 2, '.', ''), $position);
                        $result['currency'] = ProviderCurrencySummary::currency($payout['currency'] ?? null);
                        $result['allocation_reference'] = self::allocationReference($payout);
                        break;
                    }
                }
                elseif ($operation === 'update' && $parent['transaction_type'] === 'expense'
                    && !$snapshot['state'][0]['payments'] && (float) $parent['amount_paid'] > 0) {
                    // Editing metadata can show the recorded position. Settlement still requires reconciliation.
                    $result['facts'] = ['paid' => $parent['amount_paid'], 'due' => $parent['balance_due'], 'total' => $parent['total_amount']];
                }
                else {
                    $canonical=(new FinanceSettlementService($this->db))->getLockedSettlementState($clinic,$parent);
                    $result['facts'] = [
                        'paid'=>FinanceWebMoney::amount($canonical['effective_settlement'] ?? $canonical['base_settled_before']),
                        'due'=>FinanceWebMoney::amount($canonical['remaining_base']),
                        'total'=>FinanceWebMoney::amount($canonical['corrected_charge'] ?? $canonical['total_amount']),
                    ];
                }
            }
            if (in_array($operation, ['payment', 'refund', 'void', 'close_balance'], true)) {
                // Preview only. Exact replays still resolve before the writer checks currency.
                try {
                    (new FinanceBookedCurrency($this->db))->requireCompatible($clinic, (int) $parent['id'], $result['currency']);
                } catch (\DomainException $error) {
                    $result['booking_conflict'] = true;
                }
            }
            if(in_array($operation, ['refund', 'void'], true)) {
                $corrections=new InvoiceCorrectionService($this->db);
                $refundable=$corrections->supportsSchema() ? (float)$corrections->position($clinic,(int)$parent['id'],true)['refundable_base'] : (new \App\Models\FinancePaymentModel($this->db))->getNetCashPaidTotal($clinic,(int)$parent['id']);
                $result['facts']['patient_credit'] = $canonical['patient_credit_base'] ?? '0.00';
                $reversible = !empty($result['booking_conflict']) ? []
                    : \App\Models\FinancePaymentModel::reversibleReceipts($snapshot['state'][0]['payments'], $refundable);
                if ($reversible) {
                    $supportsFx = \App\Models\FinancePaymentModel::supportsExchangeFields($this->db);
                    $treasury = new FinanceTreasuryService();
                    foreach ($snapshot['state'][0]['payments'] as $paymentRow) {
                        $pid = (int) ($paymentRow['id'] ?? 0);
                        if (!isset($reversible[$pid])) {
                            continue;
                        }
                        if (\App\Models\FinancePaymentModel::reversalEvidenceIssue(
                            $paymentRow,
                            $supportsFx,
                            FinanceTransferService::SUPPORTED_CURRENCIES,
                            $treasury,
                            (string) ($result['currency'] ?? '')
                        ) !== null) {
                            unset($reversible[$pid]);
                        } else {
                            $reversible[$pid]['method'] = FinanceDocumentSummary::method($paymentRow['payment_method'] ?? null);
                        }
                    }
                }
                $result['reversible'] = $operation === 'void'
                    ? ReceiptReplacement::voidablePayments($this->db, $clinic, $actor, $snapshot['state'][0]['payments'], $reversible)
                    : $reversible;
                if ($operation === 'void') {
                    $result['ownership_excluded'] = array_keys(array_diff_key($reversible, $result['reversible']));
                }
                if ($operation === 'refund') {
                    $result['facts']['refundable']=number_format($refundable,2,'.','');
                }
            }
            if(!$this->db->transStatus()||!$this->db->transCommit())throw new \RuntimeException('Unable to read settlement context.');
            return $result;
        }
        catch(\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }
    public function claim(int $clinic,int $actor,string $operation,array $targets,array $wire,array $input):array  {
        $this->owned();
        $this->requireSchema();
        $targets=$this->ids($targets);
        $key=$wire['request_key']??null;
        $revision=$wire['settlement_revision']??null;
        if($clinic<=0||$actor<=0||!in_array($operation,self::OPERATIONS,true)||($operation!=='bulk_settle'&&count($targets)!==1)||!is_string($key)||!str_starts_with($key,$this->prefix($clinic,$actor,$operation,$targets))||!preg_match('/^[a-f0-9]{32}$/D',substr($key,strlen($this->prefix($clinic,$actor,$operation,$targets))))||!is_string($revision)||!preg_match('/^[a-f0-9]{64}$/D',$revision))throw new FinanceSettlementConflict('SETTLEMENT_CONTEXT_REQUIRED');
        $snapshot=$this->snapshot($clinic,$operation,$targets,$actor,$operation === 'correct_payment');
        $hash=hash('sha256',$this->json($this->terms($input)));
        $targetHash=$this->targetHash($targets);
        $prior = $this->priorRequest($clinic, $actor, $operation, $key, $targetHash, $hash, $revision);
        if ($prior) return $prior;
        if(!hash_equals($snapshot['revision'],$revision))throw new FinanceSettlementConflict('SETTLEMENT_STALE');
        // A statement can predate modal context issuance. Check its original
        // selection against the locked bill only after exact replay resolution.
        if ($operation === 'payment' && array_key_exists('salary_group', $input)) {
            $bill = $snapshot['parents'][$targets[0]];
            if (!is_string($input['salary_group']) || strtolower(trim((string) ($bill['expense_category'] ?? ''))) !== 'salaries'
                || !hash_equals(FinanceStatementReadService::salaryTag($clinic, (string) $bill['counterparty_name']), $input['salary_group'])
                || (new FinanceEmployeePayees($this->db))->bill($clinic, (int) $bill['id']) !== null) {
                throw new FinanceSettlementConflict('SETTLEMENT_STALE');
            }
        }
        return $this->startRequest($clinic, $actor, $operation, $key, $targetHash, $hash, $revision)
            + ['targets'=>$targets,'snapshot'=>$snapshot];
    }

    public static function validCreationKey(mixed $key): bool
    {
        return is_string($key) && preg_match('/^[A-Za-z0-9_-]{24,128}$/D', $key) === 1;
    }

    /**
     * The ordinary creation form can switch document type. Bind the entire attempt
     * before a finance ID exists. Combined checkout and receipt refunds own separate keys.
     * Only an absent key on a legacy client can opt out.
     */
    public function claimCreation(int $clinic, int $actor, array $input): ?array
    {
        if (!array_key_exists('request_key', $input) && !array_key_exists('creation_identity', $input)) {
            return null;
        }
        $this->owned();
        if ($actor <= 0 || !self::validCreationKey($input['request_key'] ?? null)) {
            throw new FinanceSettlementConflict('SETTLEMENT_CONTEXT_REQUIRED', 400);
        }
        $this->requireSchema();
        $parent = (new FinanceCreationGuard($this->db))->validateAndLock([
            'clinic_id' => $clinic, 'patient_id' => $input['patient_id'] ?? null,
            'examination_id' => $input['examination_id'] ?? null, 'transaction_type' => $input['transaction_type'],
        ], $clinic);
        // Hash case-sensitive client keys before the database's case-insensitive comparison.
        $key = 'v1.finance_create.' . hash('sha256', $input['request_key']);
        unset($input['request_key'], $input['creation_identity']);
        $target = $this->targetHash([$parent['patient_id'], $parent['examination_id']]);
        // Creation has no prior document revision. Preserve exact precision and list order.
        $hash = hash('sha256', $this->json($this->canonical($input, false)));
        $prior = $this->priorRequest($clinic, $actor, 'finance_create', $key, $target, $hash, $hash);
        if (!$prior) {
            return $this->startRequest($clinic, $actor, 'finance_create', $key, $target, $hash, $hash);
        }

        $id = $prior['result']['finance_id'] ?? null;
        if (!is_int($id) || $id <= 0) {
            throw new FinanceSettlementConflict('SETTLEMENT_RECONCILIATION_REQUIRED');
        }
        $query = $this->db->table('finances')->select('id, examination_id')->where([
            'clinic_id' => $clinic, 'id' => $id, 'created_by' => $actor,
            'patient_id' => $parent['patient_id'], 'transaction_type' => $parent['transaction_type'],
        ])->getCompiledSelect();
        $row = $this->db->query($query . ' FOR UPDATE NOWAIT')->getRowArray();
        // The request identifies the visit the operator started from. The result
        // identifies the billed visit, including zero for a combined invoice.
        $exam = $prior['result']['billed_exam'] ?? ($parent['examination_id'] ?: null);
        if (!$row || ($exam !== null && (int)$row['examination_id'] !== $exam)) {
            throw new FinanceSettlementConflict('SETTLEMENT_RECONCILIATION_REQUIRED');
        }
        // A create permission authorizes the original acknowledgement only. Never return later edits.
        $result = $prior['result'];
        $response = ['id' => $row['id']];
        if (is_int($result['api_audit_id'] ?? null) && $result['api_audit_id'] > 0
            && is_string($result['response_hash'] ?? null)) {
            $audit = $this->db->table('activity_logs')->select('metadata')->where([
                'id' => $result['api_audit_id'], 'clinic_id' => $clinic, 'user_id' => $actor,
                'action' => 'create', 'entity_type' => 'finance', 'entity_id' => $id,
            ])->get()->getRowArray();
            $original = json_decode($audit['metadata'] ?? '', true)['finance_after'] ?? null;
            if (is_array($original) && (int) ($original['id'] ?? 0) === $id
                && hash_equals($result['response_hash'], $this->creationResponseHash($original))) {
                $response = $original;
            }
        }
        return $prior + ['finance' => $response];
    }

    private function creationResponseHash(array $row): string
    {
        return hash('sha256', $this->json($this->canonical($row, false)));
    }

    public function completeCreation(array $claim, int $financeId, ?int $auditId = null, ?array $apiResponse = null, ?int $billedExam = null): void
    {
        $this->owned();
        if ($claim['replayed'] || $claim['operation'] !== 'finance_create' || $financeId <= 0) {
            throw new \LogicException('Invalid finance creation result.');
        }
        $result = ['finance_id' => $financeId];
        if ($billedExam !== null) $result['billed_exam'] = $billedExam;
        if ($apiResponse !== null) {
            if (!$auditId || (int) ($apiResponse['id'] ?? 0) !== $financeId) {
                throw new \LogicException('Missing finance creation evidence.');
            }
            // Reuse the original audit snapshot without copying notes into the request ledger.
            $result['api_audit_id'] = $auditId;
            $result['response_hash'] = $this->creationResponseHash($apiResponse);
        }
        $this->finishRequest($claim, $result);
    }

    private function priorRequest(int $clinic, int $actor, string $operation, string $key, string $targetHash, string $hash, string $revision): ?array
    {
        $row=$this->db->query('SELECT * FROM '.$this->table('finance_settlement_requests').' WHERE clinic_id=? AND request_key=? FOR UPDATE',[$clinic,$key])->getRowArray();
        if($row) {
            if((int)$row['actor_id']!==$actor||$row['operation']!==$operation||!hash_equals($row['target_hash'],$targetHash)||!hash_equals($row['input_hash'],$hash)||!hash_equals($row['expected_revision'],$revision))throw new FinanceSettlementConflict('SETTLEMENT_IDENTITY_CONFLICT');
            if(empty($row['completed_at'])||$row['result_json']===null||$row['terms_hash']===null)throw new FinanceSettlementConflict('SETTLEMENT_RECONCILIATION_REQUIRED');
            $result=json_decode($row['result_json'],true,512,JSON_THROW_ON_ERROR);
            if(!hash_equals($row['terms_hash'],hash('sha256',$this->json($result))))throw new FinanceSettlementConflict('SETTLEMENT_RECONCILIATION_REQUIRED');
            return ['id'=>(int)$row['id'],'replayed'=>true,'result'=>$result];
        }
        return null;
    }

    private function startRequest(int $clinic, int $actor, string $operation, string $key, string $targetHash, string $hash, string $revision): array
    {
        if(!$this->db->table('finance_settlement_requests')->insert(['clinic_id'=>$clinic,'actor_id'=>$actor,'operation'=>$operation,'target_hash'=>$targetHash,'request_key'=>$key,'input_hash'=>$hash,'expected_revision'=>$revision,'created_at'=>date('Y-m-d H:i:s')]))throw new \RuntimeException('Unable to persist settlement request.');
        return ['id'=>(int)$this->db->insertID(),'replayed'=>false,'clinic'=>$clinic,'operation'=>$operation];
    }

    public function complete(array $claim,array $outcome=[]):array  {
        $this->owned();
        if($claim['replayed'])throw new \LogicException('Cannot rewrite a completed operation.');
        $snapshot=$this->snapshot($claim['clinic'],$claim['operation'],$claim['targets']);
        $receipts=['finance'=>[],'provider'=>[]];
        foreach($snapshot['state'] as $state) {
            foreach($state['payments'] as $p)if(!in_array((int)$p['id'],$claim['snapshot']['receipt_ids']['finance'],true))$receipts['finance'][]=$p;
            foreach($state['provider_payments'] as $p)if(!in_array((int)$p['id'],$claim['snapshot']['receipt_ids']['provider'],true))$receipts['provider'][]=$p;
        }
        $result=['operation'=>$claim['operation'],'targets'=>$claim['targets'],'receipts'=>$receipts,'outcome'=>$outcome];
        return $this->finishRequest($claim, $result);
    }

    private function finishRequest(array $claim, array $result): array
    {
        $json=$this->json($result);
        if(!$this->db->table('finance_settlement_requests')->where('id',$claim['id'])->where('clinic_id',$claim['clinic'])->where('completed_at',null)->update(['result_json'=>$json,'terms_hash'=>hash('sha256',$json),'completed_at'=>date('Y-m-d H:i:s')])||$this->db->affectedRows()!==1)throw new \RuntimeException('Unable to complete settlement request.');
        return $result;
    }
}
