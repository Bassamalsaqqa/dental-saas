<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/** Read-only candidate keys for the existing workspace presenter, never a partial timeline. */
final class PatientWorkspaceHistoryService
{
    public const TYPES = ['examination', 'appointment', 'treatment', 'prescription', 'contract', 'imaging', 'finance', 'finance_payment', 'provider_payout', 'inventory_usage'];

    public function __construct(
        private BaseConnection $db,
        private bool $includeFinance = false,
        private bool $includePayouts = true,
        private bool $includeExaminations = false
    ) {
    }

    /**
     * The authenticated caller supplies plan eligibility; this method does not grant access.
     * Dates retain the old presenter's event source (not financial transaction date).
     * Equal dates preserve source rank and explicit legacy secondary order; previously
     * unspecified ties are stabilized by id DESC for complete traversal.
     * Returns at most limit+1 SQL rows; search work budgets belong to the presenter caller.
     * @param null|array{event_at:string,source_rank:int,source_order:int,id:int} $before
     */
    public function keys(
        int $clinicId,
        int $patientId,
        int $limit = 25,
        ?array $before = null,
        bool $contractsEnabled = false,
        bool $attachmentsEnabled = false,
        array $imagingCategories = [],
        ?string $section = null
    ): array {
        if ($clinicId <= 0 || $patientId <= 0 || $limit < 1 || $limit > 100
            || ($section !== null && !in_array($section, ['examination', 'appointment', 'treatment'], true))) {
            throw new \InvalidArgumentException('Invalid workspace history selection.');
        }
        if ($before !== null && (array_keys($before) !== ['event_at', 'source_rank', 'source_order', 'id']
            || !is_string($before['event_at']) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $before['event_at'])
            || !is_int($before['source_rank']) || $before['source_rank'] < 0 || $before['source_rank'] >= count(self::TYPES)
            || !is_int($before['source_order']) || !is_int($before['id']) || $before['id'] <= 0)) {
            throw new \InvalidArgumentException('Invalid workspace history cursor.');
        }
        $parent = $this->db->table('patients')->select('id')->where('clinic_id', $clinicId)->where('id', $patientId);
        if ($this->db->fieldExists('deleted_at', 'patients')) {
            $parent->where('deleted_at', null);
        }
        if (!$parent->get()->getRowArray()) {
            throw new \DomainException('Patient not found.');
        }
        $table = fn (string $name): string => $this->db->escapeIdentifiers($this->db->prefixTable($name));
        $patientJoin = ' JOIN ' . $table('patients') . ' p ON p.id=h.patient_id AND p.clinic_id=h.clinic_id';
        $where = 'h.clinic_id = ? AND h.patient_id = ?';
        if ($this->db->fieldExists('deleted_at', 'patients')) {
            $where .= ' AND p.deleted_at IS NULL';
        }
        $definitions = [
            'examination' => [$table('examinations') . ' h' . $patientJoin, 'h.examination_date', $where, []],
            'appointment' => [$table('appointments') . ' h' . $patientJoin, 'h.appointment_date', $where, []],
            'treatment' => [$table('treatments') . ' h' . $patientJoin, 'h.start_date', $where, []],
        ];
        if ($section === null) {
            $definitions['prescription'] = [$table('prescriptions') . ' h' . $patientJoin, 'h.prescribed_date', $where, []];
            if ($contractsEnabled) {
                $definitions['contract'] = [$table('treatment_contracts') . ' h' . $patientJoin, 'h.created_at', $where . ' AND h.deleted_at IS NULL', []];
            }
            if ($attachmentsEnabled && $imagingCategories !== []) {
                foreach ($imagingCategories as $category) {
                    if (!is_string($category)) {
                        throw new \InvalidArgumentException('Invalid imaging category.');
                    }
                }
                $definitions['imaging'] = [$table('file_attachments') . ' h JOIN ' . $table('patients') . ' p ON p.id=h.entity_id AND p.clinic_id=h.clinic_id', 'h.created_at',
                    "h.clinic_id=? AND h.entity_id=? AND h.entity_type='patient' AND h.purpose='attachment' AND h.deleted_at IS NULL"
                    . ($this->db->fieldExists('deleted_at', 'patients') ? ' AND p.deleted_at IS NULL' : '')
                    . ' AND h.category IN (' . implode(',', array_fill(0, count($imagingCategories), '?')) . ')', $imagingCategories];
            }
            if ($this->includeFinance) {
                $definitions['finance'] = [$table('finances') . ' h' . $patientJoin, 'h.created_at', $where . " AND (h.expense_category IS NULL OR h.expense_category!='inventory_cogs')", []];
                $financeJoin = ' JOIN ' . $table('finances') . ' f ON f.id=h.finance_id AND f.clinic_id=h.clinic_id JOIN ' . $table('patients') . ' p ON p.id=f.patient_id AND p.clinic_id=f.clinic_id';
                $financeWhere = 'h.clinic_id=? AND f.patient_id=?' . ($this->db->fieldExists('deleted_at', 'patients') ? ' AND p.deleted_at IS NULL' : '');
                $definitions['finance_payment'] = [$table('finance_payments') . ' h' . $financeJoin, 'COALESCE(h.payment_date,h.created_at)', $financeWhere, []];
                if ($this->includePayouts) $definitions['provider_payout'] = [$table('provider_payouts') . ' h' . $financeJoin, 'h.created_at', $financeWhere . ' AND h.patient_id=f.patient_id', []];
                if (TreatmentStock::historyAvailable($this->db)) $definitions['inventory_usage'] = [$table('inventory_usage') . ' h JOIN ' . $table('treatments') . ' t ON t.id=h.treatment_id AND t.clinic_id=h.clinic_id JOIN ' . $table('patients') . ' p ON p.id=t.patient_id AND p.clinic_id=t.clinic_id',
                    'COALESCE(h.usage_date,h.created_at)', 'h.clinic_id=? AND t.patient_id=?' . ($this->db->fieldExists('deleted_at', 'patients') ? ' AND p.deleted_at IS NULL' : ''), []];
            }
        }
        // Filter before ordering and pagination so even a cursor cannot reveal a hidden visit.
        if (!$this->includeExaminations) {
            if ($section === 'examination') {
                return ['items' => [], 'next' => null];
            }
            unset($definitions['examination']);
        }
        $parts = [];
        $binds = [];
        foreach ($definitions as $type => [$from, $date, $predicate, $extra]) {
            if ($section !== null && $type !== $section) {
                continue;
            }
            $rank = array_search($type, self::TYPES, true);
            $sourceOrder = match ($type) {
                'appointment' => 'COALESCE(TIME_TO_SEC(h.appointment_time),-1)',
                'treatment' => !$this->includeFinance ? '0' : '-COALESCE((SELECT MAX(c.id) FROM ' . $table('clinical_charge_lines') . " c WHERE c.treatment_id=h.id AND c.clinic_id=h.clinic_id AND c.source_entity_type='treatment' AND c.status!='voided'),0)",
                'finance' => '-COALESCE(TO_DAYS(h.transaction_date),0)',
                default => '0',
            };
            $parts[] = "SELECT h.id, '" . $type . "' AS event_type, " . $rank . " AS source_rank, " . $sourceOrder . " AS source_order, COALESCE(CAST(" . $date . " AS DATETIME),'1970-01-01 00:00:00') AS event_at FROM " . $from . ' WHERE ' . $predicate;
            array_push($binds, $clinicId, $patientId, ...$extra);
        }
        $sql = 'SELECT * FROM (' . implode(' UNION ALL ', $parts) . ') workspace_events';
        if ($before !== null) {
            $sql .= ' WHERE (event_at < ? OR (event_at = ? AND source_rank > ?) OR (event_at = ? AND source_rank = ? AND source_order > ?) OR (event_at = ? AND source_rank = ? AND source_order = ? AND id < ?))';
            array_push($binds, $before['event_at'], $before['event_at'], $before['source_rank'], $before['event_at'], $before['source_rank'], $before['source_order'], $before['event_at'], $before['source_rank'], $before['source_order'], $before['id']);
        }
        $result = $this->db->query($sql . ' ORDER BY event_at DESC, source_rank ASC, source_order ASC, id DESC LIMIT ' . ($limit + 1), $binds);
        if ($result === false) {
            throw new \RuntimeException('Workspace history read failed.');
        }
        $items = $result->getResultArray();
        $more = count($items) > $limit;
        if ($more) {
            array_pop($items);
        }
        foreach ($items as &$item) {
            $item['id'] = (int)$item['id'];
            $item['source_rank'] = (int)$item['source_rank'];
            $item['source_order'] = (int)$item['source_order'];
        } unset($item);
        $last = $items === [] ? null : $items[count($items) - 1];
        return ['items' => $items, 'next' => $more && $last !== null ? ['event_at' => $last['event_at'],'source_rank' => $last['source_rank'],'source_order' => $last['source_order'],'id' => $last['id']] : null];
    }
    private function clinicalQuery(int $clinicId, int $patientId, string $type, ?string $projection = null, bool $effectiveSchedule = false)
    {
        $table = ['examination' => 'examinations', 'appointment' => 'appointments', 'treatment' => 'treatments'][$type];
        $fields = [
            'examination' => 'h.id,h.examination_id,h.examination_date,h.examination_type,h.chief_complaint,h.status',
            'appointment' => 'h.id,h.appointment_date,h.appointment_time,h.appointment_type,h.chair_name,h.duration,h.notes,h.status',
            'treatment' => 'h.id,h.start_date,h.treatment_name,h.treatment_type,h.tooth_number,h.treatment_description,h.status' . ($this->includeFinance ? ',ccl.id AS clinical_charge_line_id,ccl.status AS clinical_charge_status,ccl.net_production_amount AS clinical_charge_amount,ccl.currency AS clinical_charge_currency,ccl.finance_id AS clinical_charge_finance_id,f.transaction_id AS clinical_charge_invoice_number,f.payment_status AS clinical_charge_invoice_status,f.total_amount AS clinical_charge_invoice_total,f.amount_paid AS clinical_charge_invoice_paid,f.balance_due AS clinical_charge_invoice_balance' : ''),
        ][$type];
        if ($projection === null) {
            $evidence = $type === 'appointment'
                ? ['provider_user_id', 'room_id', 'room_name_snapshot']
                : ['treating_user_id', 'treating_name_snapshot'];
            foreach ($evidence as $field) {
                if ($this->db->fieldExists($field, $table)) {
                    $fields .= ',h.' . $field;
                }
            }
        }
        $builder = $effectiveSchedule ? (new AppointmentEffectiveSchedule($this->db))->builder('h') : $this->db->table($table . ' h');
        $query = $builder->select($projection ?? $fields, $projection === null)
            ->join('patients p', 'p.id=h.patient_id AND p.clinic_id=h.clinic_id')
            ->where('h.clinic_id', $clinicId)->where('h.patient_id', $patientId);
        if ($this->db->fieldExists('deleted_at', 'patients')) {
            $query->where('p.deleted_at', null);
        }
        if ($type === 'treatment' && $this->includeFinance) {
            if ($projection === null) {
                $booked = (new FinanceBookedCurrency($this->db))->document($clinicId, 'f.id', 'f.created_at');
                $query->select($booked . ' AS clinical_charge_invoice_unit', false);
                $query->select(self::readyCharge($this->db) . ' AS clinical_charge_ready', false);
            }
            $latest = $this->db->escapeIdentifiers($this->db->prefixTable('clinical_charge_lines'));
            $query->join($latest . ' ccl', "ccl.id=(SELECT cl.id FROM " . $latest . " cl WHERE cl.treatment_id=h.id AND cl.clinic_id=h.clinic_id AND cl.source_entity_type='treatment' AND cl.status!='voided' ORDER BY cl.id DESC LIMIT 1)", 'left', false)
                ->join('finances f', 'f.id=ccl.finance_id AND f.clinic_id=ccl.clinic_id', 'left');
        }
        return $query;
    }

    private static function readyCharge(BaseConnection $db): string
    {
        return "h.status='completed' AND ccl.status='completed' AND ccl.source_entity_id=h.id
            AND ccl.patient_id=h.patient_id AND ccl.finance_id IS NULL AND ccl.net_production_amount > 0 AND NOT "
            . \App\Models\ClinicalChargeLineModel::conflictProjection($db);
    }

    /** At most one detail row per requested candidate key; no clinical narratives beyond the existing summary fields. */
    public function clinicalRows(int $clinicId, int $patientId, array $keys): array
    {
        if ($clinicId <= 0 || $patientId <= 0 || count($keys) > 100) {
            throw new \InvalidArgumentException('Invalid clinical history batch.');
        }
        $result = ['examinations' => [],'appointments' => [],'treatments' => []];
        foreach (['examination' => 'examinations','appointment' => 'appointments','treatment' => 'treatments'] as $type => $plural) {
            if ($type === 'examination' && !$this->includeExaminations) {
                continue;
            }
            $ids = [];
            foreach ($keys as $key) {
                if (($key['event_type'] ?? null) === $type) {
                    if (!is_int($key['id'] ?? null) || $key['id'] <= 0) {
                        throw new \InvalidArgumentException('Invalid history key.');
                    }$ids[] = $key['id'];
                }
            }
            if ($ids !== []) {
                $result[$plural] = $this->clinicalQuery($clinicId, $patientId, $type)->whereIn('h.id', array_values(array_unique($ids)))->get()->getResultArray();
            }
        }
        return $result;
    }

    /** Share identical detail projections only within this workspace read. */
    public function workspaceRows(int $clinicId, int $patientId, array $pages): array
    {
        $types = ['examination' => 'examinations', 'appointment' => 'appointments', 'treatment' => 'treatments'];
        $empty = array_fill_keys(array_values($types), []);
        $slices = [];
        $unique = $empty;
        foreach ($pages as $section => $page) {
            if ($clinicId <= 0 || $patientId <= 0 || count($page['items']) > 100
                || ($section !== 'timeline' && !isset($empty[$section]))) {
                throw new \InvalidArgumentException('Invalid workspace page.');
            }
            $slices[$section] = $empty;
            foreach ($page['items'] as $key) {
                $table = $types[$key['event_type']] ?? null;
                if ($table === null) {
                    continue;
                }
                if (!is_int($key['id'] ?? null) || $key['id'] <= 0) {
                    throw new \InvalidArgumentException('Invalid history key.');
                }
                $unique[$table][$key['id']] = $key;
                $slices[$section][$table][] = $key['id'];
            }
        }
        foreach ($unique as $table => $keys) {
            $rows = [];
            foreach (array_chunk($keys, 100) as $batch) {
                $details = $this->clinicalRows($clinicId, $patientId, $batch);
                $rows += array_column($details[$table], null, 'id');
            }
            foreach ($slices as $section => $slice) {
                $slices[$section][$table] = [];
                foreach ($slice[$table] as $id) {
                    if (isset($rows[$id])) {
                        $slices[$section][$table][] = $rows[$id];
                    }
                }
            }
        }
        return $slices;
    }

    /** Complete overview summaries do not depend on the currently visible history page. */
    public function summary(int $clinicId, int $patientId, string $clinicToday, ?string $clinicNowTime = null, bool $includeLatest = true, ?array $completeTimeline = null): array
    {
        if ($clinicId <= 0 || $patientId <= 0 || !ClinicSchedulingSettings::validDate($clinicToday)) {
            throw new \InvalidArgumentException('Invalid workspace summary context.');
        }
        $latest = [];
        $sections = ['examination'=>['examinations','examination_date'], 'appointment'=>['appointments','appointment_date'], 'treatment'=>['treatments','start_date']];
        $counts = ['examinations' => 0];
        if (!$this->includeExaminations) {
            unset($sections['examination']);
        }
        if (!$includeLatest && $completeTimeline !== null) {
            foreach ($sections as [$table]) $counts[$table] = count($completeTimeline[$table]);
            $activeCount = count(array_filter($completeTimeline['treatments'],
                static fn(array $row): bool => !in_array($row['status'] ?? null, ['completed','cancelled'], true)));
        } else {
            // One snapshot for the tab badges. Aggregate separately to avoid multiplying visits by treatments.
            $query = $this->db->table('patients p')->where(['p.id'=>$patientId, 'p.clinic_id'=>$clinicId])
                ->join('treatments t', 't.patient_id=p.id AND t.clinic_id=p.clinic_id', 'left')
                ->select("COUNT(t.id) treatments, COUNT(CASE WHEN t.status IN ('completed','cancelled') THEN NULL ELSE t.id END) active_count", false)
                ->groupBy(['p.id','p.clinic_id']);
            if ($this->db->fieldExists('deleted_at', 'patients')) $query->where('p.deleted_at', null);
            foreach ($sections as [$table]) {
                if ($table === 'treatments') continue;
                $query->selectSubquery($this->db->table($table)->selectCount('id')
                    ->where(['clinic_id'=>$clinicId,'patient_id'=>$patientId]), $table);
            }
            $totals = $query->get()->getRowArray();
            foreach ($sections as [$table]) $counts[$table] = (int) ($totals[$table] ?? 0);
            $activeCount = (int) ($totals['active_count'] ?? 0);
        }
        foreach ($includeLatest ? $sections : [] as $type => [$table,$date]) {
            $latestQuery = $this->clinicalQuery($clinicId, $patientId, $type)->orderBy('h.'.$date, 'DESC');
            if ($type === 'appointment') {
                $latestQuery->orderBy('h.appointment_time', 'ASC');
            }
            if ($type === 'treatment' && $this->includeFinance) {
                $latestQuery->orderBy('ccl.id', 'DESC');
            }
            $latest[$table] = $latestQuery->orderBy('h.id', 'DESC')->limit(1)->get()->getRowArray();
        }
        [$lastCompleted, $next] = $counts['appointments']
            ? $this->visitSummary($clinicId, $patientId, $clinicToday, $clinicNowTime) : [null, null];
        $open = $this->includeFinance ? self::readyCharge($this->db) : '0';
        $rows = !$this->includeFinance || !$counts['treatments'] ? [] : $this->clinicalQuery($clinicId, $patientId, 'treatment', "
            ccl.currency, ccl.net_production_amount, ($open) AS is_open,
            COALESCE(f.balance_due,0)>0.009 AS unpaid
        ")->where("($open OR (ccl.status='invoiced' AND ccl.finance_id>0))", null, false)->get()->getResultArray();
        $charges = [];
        $paid = $unpaid = 0;
        foreach ($rows as $row) {
            if ($row['is_open']) {
                $charges[] = $row;
            } elseif ($row['unpaid']) {
                $unpaid++;
            } else {
                $paid++;
            }
        }
        $total = FinanceDocumentSummary::nativeTotals($charges);
        return ['counts' => $counts,'latest' => $latest,'last_completed_appointment' => $lastCompleted['appointment_date'] ?? null,
            'next_appointment' => $next,'active_treatments' => $activeCount,
            'clinical_billing' => [
                'open_count' => count($charges), 'open_amount' => $total['amount'], 'open_display' => $total['display'],
                'paid_count' => $paid, 'unpaid_count' => $unpaid,
            ]];
    }

    private function visitSummary(int $clinicId, int $patientId, string $clinicToday, ?string $clinicNowTime): array
    {
        // A scheduled slot, a plan or a note alone does not establish attendance.
        $completed = $this->clinicalQuery($clinicId, $patientId, 'appointment', 'h.appointment_date', true)
            ->where('h.status', 'completed')->where('h.appointment_date <=', $clinicToday);
        if ($this->db->fieldExists('deleted_at', 'appointments')) {
            $completed->where('h.deleted_at', null);
        }
        $lastCompleted = $completed->orderBy('h.appointment_date', 'DESC')->limit(1)->get()->getRowArray();
        $nextQuery = $this->clinicalQuery($clinicId, $patientId, 'appointment', effectiveSchedule: true)
            ->groupStart()->whereNotIn('h.status', ['cancelled', 'completed', 'no_show'])->orWhere('h.status', null)->groupEnd();
        if ($clinicNowTime !== null && preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]$/D', $clinicNowTime) === 1) {
            $nextQuery->groupStart()
                ->where('h.appointment_date >', $clinicToday)
                ->orGroupStart()
                    ->where('h.appointment_date', $clinicToday)
                    ->where('h.appointment_time >=', $clinicNowTime)
                ->groupEnd()
            ->groupEnd();
        } else {
            $nextQuery->where('h.appointment_date >=', $clinicToday);
        }
        $next = $nextQuery->orderBy('h.appointment_date', 'ASC')->orderBy('h.appointment_time', 'ASC')->orderBy('h.id', 'ASC')->limit(1)->get()->getRowArray();
        return [$lastCompleted, $next];
    }

    /** Complete same-day counts with at most one displayed link per clinical type/date. */
    public function sameDay(int $clinicId, int $patientId, array $dates): array
    {
        if ($clinicId <= 0 || $patientId <= 0 || count($dates) > 100) {
            throw new \InvalidArgumentException('Invalid same-day clinical selection.');
        }
        foreach ($dates as $date) {
            if (!ClinicSchedulingSettings::validDate($date)) {
                throw new \InvalidArgumentException('Invalid clinical date.');
            }
        }
        $dates = array_values(array_unique($dates));
        if ($dates === []) {
            return [];
        }
        $charges = $result = [];
        foreach (['examination' => ['examination_date','examination_id','examinations'],'treatment' => ['start_date','treatment_name','treatments']] as $type => [$dateField,$labelField,$plural]) {
            if ($type === 'examination' && !$this->includeExaminations) {
                continue;
            }
            $order = $type === 'treatment' && $this->includeFinance ? 'ccl.id DESC,h.id DESC' : 'h.id ASC';
            $withCharges = $type === 'treatment' && $this->includeFinance;
            $projection = 'h.id,h.'.$dateField.' AS clinical_date,h.'.$labelField.' AS label,COUNT(*) OVER(PARTITION BY h.'.$dateField.') AS record_count,ROW_NUMBER() OVER(PARTITION BY h.'.$dateField.' ORDER BY '.$order.') AS rn'
                . ($withCharges ? ',ccl.id AS charge_id,ccl.currency,ccl.net_production_amount' : '');
            $inner = $this->clinicalQuery($clinicId, $patientId, $type, $projection)->whereIn('h.'.$dateField, $dates)->getCompiledSelect();
            $read = $this->db->query('SELECT * FROM ('.$inner.') same_day_records WHERE rn=1'
                . ($withCharges ? ' OR charge_id IS NOT NULL' : ''));
            if ($read === false) {
                throw new \RuntimeException('Same-day clinical read failed.');
            }
            foreach ($read->getResultArray() as $row) {
                $date = substr($row['clinical_date'], 0, 10);
                $result[$date] ??= ['examination_count' => 0,'treatment_count' => 0,'examinations' => [],'treatments' => [],'captured_amount' => 0.0];
                if (!empty($row['charge_id'])) {
                    $charges[$date][] = $row;
                }
                if ((int) $row['rn'] !== 1) {
                    continue;
                }
                $result[$date][$type.'_count'] = (int)$row['record_count'];
                $result[$date][$plural] = [['id' => (int)$row['id'],'label' => (string)$row['label']]];
            }
        }
        foreach ($charges as $date => $rows) {
            $total = FinanceDocumentSummary::nativeTotals($rows);
            $result[$date]['captured_amount'] = $total['amount'];
            $result[$date]['captured_display'] = $total['display'];
        }
        return $result;
    }

}
