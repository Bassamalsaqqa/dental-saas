<?php
namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/** Set-based, base-currency read projection. No mutation and no settlement-history hydration. */
final class InvoiceCorrectionReadService
{
    public function __construct(private BaseConnection $db) {}
    private array $clinicTimezones = [];
    public function currentDate(int $clinic): string
    {
        $zone = $this->clinicTimezones[$clinic] ??= (new ClinicSchedulingSettings($this->db))->timezone($clinic);
        return (new \DateTimeImmutable('now', $zone))->format('Y-m-d');
    }
    private function table(string $name): string { return $this->db->escapeIdentifiers($this->db->prefixTable($name)); }
    private function day(?string $day): ?string
    {
        if ($day === null) { return null; }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        if (!$date || $date->format('Y-m-d') !== $day) { throw new \DomainException('Invalid accounting report date.'); }
        return $day;
    }
    /** Older patient moves copied the source date. Resolve the issue day before any period filter. */
    private function moveDates(int $clinic, ?string $selection): string
    {
        $corrections = $this->table('invoice_corrections');
        $audit = $this->table('activity_logs');
        $finances = $this->table('finances');
        $value = static fn(string $column, string $path) =>
            "JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID({$column}),{$column},NULL),'$.{$path}'))";
        $replacement = $value('c.snapshot_json', 'replacement_finance_id');
        $issuedTarget = $value('metadata', 'replacement_finance_id');
        $createdSource = $value('metadata', 'source_finance_id');
        $hash = $value('metadata', 'request_hash');
        // Match the grouped target, including malformed evidence casting to the same ID.
        $scope = static fn(string $target) => $selection === null ? '' : " AND {$target} IN ({$selection})";
        $snapshotScope = $scope("CAST({$replacement} AS UNSIGNED)");
        $issuedScope = $scope("CAST({$issuedTarget} AS UNSIGNED)");
        $createdScope = $scope('entity_id');
        // Group the three independent records by target. Missing or duplicate evidence must never multiply balances.
        return "SELECT target_id, MAX(target_patient) patient_id,
            CASE WHEN COUNT(*)=3 AND COUNT(DISTINCT kind)=3 AND MIN(evidence_valid)=1
                AND COUNT(source_id)=3 AND MIN(source_id)=MAX(source_id) AND MIN(source_id)<>target_id
                AND COUNT(correction_id)=2 AND MIN(correction_id)=MAX(correction_id)
                AND COUNT(digest)=3 AND MIN(digest)=MAX(digest) AND MIN(digest) REGEXP '^[a-f0-9]{64}$'
                AND MAX(target_patient)>0 AND MAX(target_patient)<>MAX(source_patient)
                THEN MAX(issue_day) END issue_day
            FROM (
                SELECT 1 kind, CAST({$replacement} AS UNSIGNED) target_id, c.finance_id source_id,
                    c.id correction_id, BINARY c.request_hash digest, DATE(c.issued_at) issue_day,
                    c.patient_id source_patient, NULL target_patient,
                    IF(src.id IS NOT NULL AND c.document_mode='operational'
                        AND {$value('c.snapshot_json','invoice.id')}=c.finance_id
                        AND {$value('c.snapshot_json','invoice.patient_id')}=c.patient_id
                        AND {$value('c.snapshot_json','invoice.clinic_id')}=c.clinic_id
                        AND {$replacement} REGEXP '^[1-9][0-9]*$',1,0) evidence_valid
                FROM {$corrections} c LEFT JOIN {$finances} src ON src.clinic_id=c.clinic_id
                    AND src.id=c.finance_id AND src.patient_id=c.patient_id AND src.transaction_type='invoice'
                WHERE c.clinic_id={$clinic} AND {$replacement} IS NOT NULL{$snapshotScope}
                UNION ALL
                SELECT 2, CAST({$issuedTarget} AS UNSIGNED), entity_id,
                    CAST({$value('metadata','correction_id')} AS UNSIGNED), BINARY {$hash}, NULL, NULL, NULL,
                    IF({$issuedTarget} REGEXP '^[1-9][0-9]*$' AND {$value('metadata','correction_id')} REGEXP '^[1-9][0-9]*$',1,0)
                FROM {$audit} WHERE clinic_id={$clinic} AND entity_type='finance'
                    AND action='invoice_correction_issued' AND {$issuedTarget} IS NOT NULL{$issuedScope}
                UNION ALL
                SELECT 3, entity_id, CAST({$createdSource} AS UNSIGNED), NULL, BINARY {$hash}, NULL, NULL,
                    CAST({$value('metadata','finance_after.patient_id')} AS UNSIGNED),
                    IF({$createdSource} REGEXP '^[1-9][0-9]*$' AND {$value('metadata','finance_after.id')}=entity_id
                        AND {$value('metadata','finance_after.clinic_id')}=clinic_id
                        AND {$value('metadata','finance_after.transaction_type')}='invoice',1,0)
                FROM {$audit} WHERE clinic_id={$clinic} AND entity_type='finance'
                    AND action='create'{$createdScope} AND {$createdSource} IS NOT NULL
            ) evidence GROUP BY target_id";
    }

    /** Caller-supplied dates are validated and escaped; identifiers are fixed source constants. */
    private function sql(int $clinic, ?string $asOf = null, ?string $start = null, ?string $end = null, array $ids = [], bool $aging = false, ?int $patient = null, bool $allBalances = false): string
    {
        if ($clinic <= 0) { throw new \DomainException('Invalid accounting clinic.'); }
        $asOf = $this->day($asOf); $start = $this->day($start); $end = $this->day($end);
        $f = $this->table('finances'); $p = $this->table('finance_payments');
        $c = $this->table('invoice_corrections'); $a = $this->table('invoice_credit_applications'); $r = $this->table('invoice_credit_application_reversals');
        $partialCorrectionSchema = false;
        $linked = $this->db->tableExists(ReceiptAllocation::TABLE);
        if ($aging || $linked) {
            $hasCorrections = $this->db->tableExists('invoice_corrections');
            $hasApplications = $this->db->tableExists('invoice_credit_applications');
            $hasReversals = $this->db->tableExists('invoice_credit_application_reversals');
            $partialCorrectionSchema = ($hasCorrections || $hasApplications || $hasReversals)
                && !($hasCorrections && $hasApplications && $hasReversals);
            if (!$hasCorrections) {
                $c = '(SELECT NULL id, NULL clinic_id, NULL finance_id, NULL amount_base, NULL amount_original, NULL document_mode, NULL issued_at WHERE 1=0)';
            }
            if (!$hasApplications) {
                $a = '(SELECT NULL id, NULL clinic_id, NULL source_finance_id, NULL target_finance_id, NULL amount_base, NULL created_at WHERE 1=0)';
            }
            if (!$hasReversals) {
                $r = '(SELECT NULL clinic_id, NULL application_id, NULL created_at WHERE 1=0)';
            }
        }
        $cut = $asOf === null ? null : $this->db->escape($asOf . ' 23:59:59');
        $included = $cut === null ? '1' : 'payment_date <= ' . $cut;
        $creditCut = $cut === null ? '' : ' AND issued_at <= ' . $cut;
        $appCut = $cut === null ? '' : ' AND a.created_at <= ' . $cut;
        $returnCut = $cut === null ? '' : ' AND r.created_at <= ' . $cut;
        $transactionDate = $this->db->fieldExists('transaction_date', 'finances') ? 'f.transaction_date' : 'NULL';
        $selection = null;
        $invoiceWhere = '';
        $financeSelection = ''; $applicationSelection = '';
        if ($patient !== null) {
            if ($patient < 1) throw new \DomainException('Invalid patient.');
            $invoiceWhere .= " AND f.patient_id={$patient}";
            $selection = "SELECT id FROM {$f} WHERE clinic_id={$clinic} AND patient_id={$patient} AND transaction_type='invoice'";
        }
        if ($ids !== []) {
            $ids = FinanceBookedCurrency::invoiceIds($ids);
            $selection = implode(',', $ids);
            $invoiceWhere .= ' AND f.id IN (' . $selection . ')';
        }
        if (isset($selection)) {
            $financeSelection = ' AND finance_id IN (' . $selection . ')';
            $applicationSelection = ' AND (a.source_finance_id IN (' . $selection . ') OR a.target_finance_id IN (' . $selection . '))';
        }
        $moveJoin = '';
        $moveGap = '0';
        if (($asOf !== null || $start !== null || $end !== null)
            && ($hasCorrections ?? $this->db->tableExists('invoice_corrections'))
            && $this->db->fieldExists('snapshot_json', 'invoice_corrections') && $this->db->tableExists('activity_logs')) {
            $moveJoin = "LEFT JOIN ({$this->moveDates($clinic, $selection)}) moved ON moved.target_id=f.id";
            $moveGap = '(moved.target_id IS NOT NULL AND (moved.issue_day IS NULL OR NOT (moved.patient_id <=> f.patient_id)))';
            $transactionDate = "COALESCE(moved.issue_day,{$transactionDate})";
        }
        $paidDate = $this->db->fieldExists('paid_date', 'finances') ? 'f.paid_date' : 'NULL';
        $docDate = 'COALESCE(' . $transactionDate . ', ' . $paidDate . ', DATE(f.created_at))';
        $where = "f.clinic_id={$clinic} AND f.transaction_type='invoice'";
        // Settlement dates select report periods, but never establish invoice existence.
        $issuanceDate = 'COALESCE(' . $transactionDate . ', DATE(f.created_at))';
        if ($asOf !== null) { $where .= ' AND ' . $issuanceDate . ' <= ' . $this->db->escape($asOf); }
        if ($start !== null) { $where .= ' AND ' . $docDate . ' >= ' . $this->db->escape($start); }
        if ($end !== null) { $where .= ' AND ' . $docDate . ' <= ' . $this->db->escape($end); }
        $where .= $invoiceWhere;
        $hasTotal = $this->db->fieldExists('total_amount', 'finances');
        $line = '(f.amount-COALESCE(f.discount_amount,0)+COALESCE(f.tax_amount,0))';
        $gross = $hasTotal ? "COALESCE(f.total_amount, {$line})" : $line;
        // Mirror FinanceWebMoney::conflictingInvoiceTotal on the original terms, before any corrections.
        $original = $this->db->fieldExists('amount_original', 'finances') ? 'COALESCE(f.amount_original,0)' : '0';
        $conflict = $hasTotal ? "COALESCE(f.total_amount=0 AND {$original}=0 AND f.payment_status='pending'
            AND COALESCE(f.amount_paid,0)=0 AND f.balance_due>0 AND f.balance_due=ROUND({$line},2),0)" : '0';
        // All amount columns below are persisted base-currency amounts, never original currencies.
        $historyAppCut = $cut === null ? '' : ' AND history_a.created_at <= ' . $cut;
        $activeApps = "SELECT a.* FROM {$a} a WHERE a.clinic_id={$clinic}{$applicationSelection}{$appCut} AND NOT EXISTS (SELECT 1 FROM {$r} r WHERE r.clinic_id=a.clinic_id AND r.application_id=a.id{$returnCut})";
        $evidenceJoin = '';
        $reportFields = '';
        $editedAfterCutoff = '0';
        $currencyGap = '0';
        if ($aging) {
            $currency = new FinanceBookedCurrency($this->db);
            if ($ids && $cut !== null) {
                $evidenceJoin = "LEFT JOIN {$currency->invoiceEvidence($clinic, $cut, $ids)} proof ON proof.id=f.id";
                $booked = 'proof.booked_currency';
                $currencyGap = 'proof.currency_gap';
            } else {
                $booked = $currency->document($clinic, 'f.id', 'f.created_at');
                if ($cut !== null) { $currencyGap = $currency->paymentGap($clinic, $cut); }
            }
            $reportFields = "f.updated_at, {$booked} booked_currency,";
        }
        if ($aging && $cut !== null) {
            $audit = $this->table('activity_logs');
            $changed = FinanceHistoryAudit::receivableChanged('audit');
            $editedAfterCutoff = "EXISTS (SELECT 1 FROM {$audit} audit
                WHERE audit.clinic_id=f.clinic_id AND audit.entity_type='finance'
                    AND audit.entity_id=f.id AND audit.action='update' AND audit.created_at>{$cut}
                    AND ({$changed}))";
        }
        $linkJoin = '';
        $linkAmount = '0';
        $linkHistory = '0';
        if ($linked) {
            $links = $this->table(ReceiptAllocation::TABLE);
            $linkFilter = isset($selection) ? ' AND invoice_id IN (' . $selection . ')' : '';
            $through = $asOf === null ? '1=1' : 'business_date <= '.$this->db->escape($asOf);
            // Count all links to distinguish a later settlement from an undated legacy cache.
            $linkJoin = "LEFT JOIN (SELECT invoice_id, SUM(IF({$through},amount_base,0)) amount,
                    MIN(IF({$through},BINARY currency,NULL)) first_unit, MAX(IF({$through},BINARY currency,NULL)) last_unit
                FROM {$links} WHERE clinic_id={$clinic} AND invoice_id IS NOT NULL{$linkFilter}
                GROUP BY invoice_id) links ON links.invoice_id=f.id";
            $currencyGap = "({$currencyGap} OR (links.first_unit IS NOT NULL AND
                (NOT (links.first_unit <=> BINARY f.currency) OR NOT (links.last_unit <=> BINARY f.currency))))";
            $linkAmount = 'COALESCE(links.amount,0)';
            $linkHistory = '(links.invoice_id IS NOT NULL)';
        }
        $raw = "SELECT f.id,f.patient_id,f.transaction_id,f.payment_status,{$conflict} total_conflict,{$reportFields}{$editedAfterCutoff} edited_after_cutoff,{$currencyGap} currency_gap,f.due_date,{$transactionDate} transaction_date,f.created_at,COALESCE(f.balance_due,0) cached_balance,COALESCE(f.amount_paid,0) cached_paid,({$gross})+COALESCE(c.increases,0) gross,COALESCE(c.increases,0) increases,
            COALESCE(p.n,0) payment_count,COALESCE(p.all_n,0) all_payment_count,COALESCE(p.cash,0) cash,COALESCE(p.adjustments,0) adjustments,COALESCE(p.invalid,0) payment_invalid,
            {$linkHistory} linked, {$linkHistory} + COALESCE(c.n,0) + EXISTS(SELECT 1 FROM {$a} history_a WHERE history_a.clinic_id=f.clinic_id AND history_a.source_finance_id=f.id{$historyAppCut}) + EXISTS(SELECT 1 FROM {$a} history_a WHERE history_a.clinic_id=f.clinic_id AND history_a.target_finance_id=f.id{$historyAppCut}) affected,COALESCE(c.credits,0) credits,(COALESCE(c.invalid,0) OR {$moveGap}) credit_invalid,
            COALESCE(o.amount,0) outgoing,COALESCE(i.amount,0)+{$linkAmount} incoming,COALESCE(o.invalid,0)+COALESCE(i.invalid,0) application_invalid
            FROM {$f} f {$moveJoin} {$linkJoin} {$evidenceJoin}
            LEFT JOIN (
                SELECT finance_id,COUNT(*) all_n,COUNT(IF({$included},1,NULL)) n,
                    SUM(IF({$included},CASE WHEN type='payment' THEN amount WHEN type IN ('refund','void') THEN -amount ELSE 0 END,0)) cash,
                    SUM(IF({$included} AND type='adjustment',amount,0)) adjustments,
                    SUM(IF({$included},amount<0 OR amount>9999999999.99 OR type NOT IN ('payment','refund','void','adjustment'),0)) invalid
                FROM {$p} WHERE clinic_id={$clinic}{$financeSelection} GROUP BY finance_id
            ) p ON p.finance_id=f.id
            LEFT JOIN (SELECT finance_id,COUNT(*) n,SUM(IF(document_mode='operational_debit',0,amount_base)) credits,
                SUM(IF(document_mode='operational_debit',-amount_base,0)) increases,
                SUM(document_mode IS NULL OR amount_base IS NULL OR amount_original IS NULL
                    OR BINARY document_mode NOT IN ('operational','internal','operational_debit')
                    OR IF(document_mode='operational_debit',amount_base>=0 OR amount_base<>amount_original,amount_base<0 OR amount_original<0)
                    OR ABS(amount_base)>9999999999.99) invalid FROM {$c} correction_rows WHERE clinic_id={$clinic}{$financeSelection}{$creditCut} GROUP BY finance_id) c ON c.finance_id=f.id
            LEFT JOIN (SELECT source_finance_id,COUNT(*) n,SUM(amount_base) amount,SUM(amount_base<0 OR amount_base>9999999999.99) invalid FROM ({$activeApps}) a GROUP BY source_finance_id) o ON o.source_finance_id=f.id
            LEFT JOIN (SELECT target_finance_id,COUNT(*) n,SUM(amount_base) amount,SUM(amount_base<0 OR amount_base>9999999999.99) invalid FROM ({$activeApps}) a GROUP BY target_finance_id) i ON i.target_finance_id=f.id
            WHERE {$where}";
        $legacy = $asOf === null ? "CASE WHEN all_payment_count=0 AND cached_paid>0 AND cached_paid>=gross AND payment_status='paid' THEN cached_paid ELSE 0 END" : '0';
        $legacyInvalid = $asOf === null
            ? "(all_payment_count=0 AND linked=0 AND NOT (cached_paid=0 AND payment_status IN ('pending','overdue','unpaid','cancelled')) AND NOT (cached_paid>0 AND cached_paid>=gross AND payment_status='paid') AND NOT (cached_paid=0 AND payment_status='paid' AND affected>0))"
            : ($aging
                ? "(all_payment_count=0 AND linked=0 AND (cached_paid<>0 OR COALESCE(payment_status,'') IN ('paid','partial')) AND gross<>0)"
                : '(all_payment_count=0 AND cached_paid>0)');
        $project = $asOf === null && !$allBalances ? 'affected>0' : '1=1';
        $missingEvidence = $partialCorrectionSchema ? 1 : 0;
        $normalized = "SELECT x.*,adjustments+({$legacy}) effective_adjustments,({$project}) projected,
            CASE WHEN total_conflict THEN 1 WHEN ({$project}) THEN ({$missingEvidence}=1 OR edited_after_cutoff=1 OR currency_gap=1 OR gross IS NULL OR gross<0 OR gross>9999999999.99 OR cached_paid<0 OR cached_paid>9999999999.99 OR incoming<0 OR incoming>9999999999.99 OR outgoing>9999999999.99 OR cash<0 OR cash+adjustments>gross OR credits<0 OR credits>gross OR outgoing>cash OR payment_invalid>0 OR credit_invalid>0 OR application_invalid>0 OR ({$legacyInvalid})) ELSE 0 END invalid
            FROM ({$raw}) x";
        return "SELECT n.*,CASE WHEN total_conflict THEN NULL WHEN projected THEN GREATEST(0,gross-credits-cash-effective_adjustments+outgoing-incoming) ELSE cached_balance END remaining,
            CASE WHEN projected THEN LEAST(GREATEST(0,cash-outgoing+incoming),GREATEST(0,cash+effective_adjustments-outgoing+incoming-gross+credits)) ELSE 0 END patient_credit,
            cash+effective_adjustments ledger_settled FROM ({$normalized}) n";
    }
    public function datedReceivableProjection(int $clinic, string $asOf, array $ids = [], ?int $patient = null): string
    {
        return $this->sql($clinic, $asOf, ids: $ids, aging: true, patient: $patient);
    }

    private function assertValid(array $row): void
    {
        if ((int)($row['invalid'] ?? 0)>0) { throw new \DomainException('Invoice correction report requires reconciliation; historical unledgered settlements cannot be dated implicitly.'); }
    }
    /** A picker may omit unreconciled documents. Reports must still reject incomplete totals. */
    public function replacementBalances(int $clinic, array $ids): array
    {
        $balances = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $projection = $this->sql($clinic, ids: $chunk, allBalances: true);
            $rows = $this->db->query("SELECT id,remaining FROM ($projection) p WHERE invalid=0")->getResultArray();
            $balances += array_column($rows, 'remaining', 'id');
        }
        return $balances;
    }

    public function positions(int $clinic, array $ids, ?string $asOf = null): array
    {
        $result=[];
        foreach (array_chunk(array_values(array_unique(array_map('intval',$ids))),500) as $chunk) {
            foreach ($this->db->query($this->sql($clinic,$asOf,null,null,$chunk))->getResultArray() as $row) {
                $this->assertValid($row);
                if (!(int)$row['projected']) { continue; }
                $pos=InvoiceCorrectionPosition::calculate(InvoiceCorrectionMoney::nonNegative($row['gross']),InvoiceCorrectionMoney::nonNegative($row['credits']),InvoiceCorrectionMoney::nonNegative($row['cash']),InvoiceCorrectionMoney::nonNegative($row['effective_adjustments']),InvoiceCorrectionMoney::nonNegative($row['outgoing']),InvoiceCorrectionMoney::nonNegative($row['incoming']));
                foreach(['total_amount'=>'gross','remaining_base'=>'outstanding','credited_base'=>'credits','incoming_base'=>'incoming_allocations','outgoing_base'=>'outgoing_allocations','patient_credit_base'=>'patient_credit','net_cash_base'=>'cash_net'] as $alias=>$key) { $pos[$alias]=$pos[$key];$pos[$alias.'_cents']=$pos[$key.'_cents']; }
                $pos['ledger_settled']=InvoiceCorrectionMoney::decimal(InvoiceCorrectionMoney::nonNegative($row['ledger_settled']));
                $pos['increases']=$row['increases'];
                $result[(int)$row['id']]=$pos;
            }
        }
        return $result;
    }
    /** Database aggregate over the entire eligible set, never a capped detail page. */
    public function summary(int $clinic, ?string $asOf = null, ?string $start = null, ?string $end = null): array
    {
        $today=$this->db->escape($this->day($asOf) ?? $this->currentDate($clinic));
        $sql=$this->sql($clinic,$asOf,$start,$end);
        $row=$this->db->query("SELECT COALESCE(SUM(invalid),0) invalid,COALESCE(SUM(increases),0) invoice_increases,COALESCE(SUM(credits),0) credited_invoice_total,COALESCE(SUM(patient_credit),0) patient_credit_liability,
            COALESCE(SUM(CASE WHEN payment_status<>'cancelled' AND remaining>0 THEN remaining ELSE 0 END),0) pending_amount,
            COALESCE(SUM(CASE WHEN payment_status<>'cancelled' AND remaining>0 AND due_date<{$today} THEN remaining ELSE 0 END),0) overdue_amount,
            COALESCE(SUM(payment_status<>'cancelled' AND remaining>0),0) invoice_count,
            COALESCE(SUM(CASE WHEN payment_status<>'cancelled' AND remaining>0 AND COALESCE(due_date,transaction_date,DATE(created_at))>={$today} THEN remaining ELSE 0 END),0) current,
            COALESCE(SUM(CASE WHEN payment_status<>'cancelled' AND remaining>0 AND DATEDIFF({$today},COALESCE(due_date,transaction_date,DATE(created_at))) BETWEEN 1 AND 30 THEN remaining ELSE 0 END),0) days_1_30,
            COALESCE(SUM(CASE WHEN payment_status<>'cancelled' AND remaining>0 AND DATEDIFF({$today},COALESCE(due_date,transaction_date,DATE(created_at))) BETWEEN 31 AND 60 THEN remaining ELSE 0 END),0) days_31_60,
            COALESCE(SUM(CASE WHEN payment_status<>'cancelled' AND remaining>0 AND DATEDIFF({$today},COALESCE(due_date,transaction_date,DATE(created_at))) BETWEEN 61 AND 90 THEN remaining ELSE 0 END),0) days_61_90,
            COALESCE(SUM(CASE WHEN payment_status<>'cancelled' AND remaining>0 AND DATEDIFF({$today},COALESCE(due_date,transaction_date,DATE(created_at)))>90 THEN remaining ELSE 0 END),0) days_91_plus
            FROM ({$sql}) q")->getRowArray();
        $this->assertValid($row);return $row;
    }
    public function agingDetail(int $clinic, ?string $asOf, int $limit): array
    {
        $sql=$this->sql($clinic,$asOf);$limit=max(1,min($limit,10000));
        // Invalid history is ordered ahead of valid rows, so LIMIT cannot hide a reconciliation error.
        $rows=$this->db->query("SELECT q.*,p.first_name,p.last_name,p.patient_id patient_number FROM ({$sql}) q LEFT JOIN ".$this->table('patients')." p ON p.clinic_id={$clinic} AND p.id=q.patient_id WHERE q.invalid>0 OR (q.payment_status<>'cancelled' AND q.remaining>0) ORDER BY q.invalid DESC,q.due_date ASC,q.id ASC LIMIT {$limit}")->getResultArray();
        foreach($rows as &$row){$this->assertValid($row);$row['balance_due']=$row['remaining'];$row['total_amount']=$row['gross'];}
        unset($row);return $rows;
    }
}
