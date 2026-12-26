<?php

namespace App\Models;

class InventoryBatchModel extends TenantAwareModel
{
    protected $table = 'inventory_batches';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $protectFields = true;
    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    protected $allowedFields = [
        'clinic_id',
        'inventory_id',
        'lot_number',
        'expiry_date',
        'received_qty',
        'remaining_qty',
        'unit_cost',
        'currency',
        'source_movement_id',
        'notes',
        'created_by',
    ];

    protected $validationRules = [
        'inventory_id' => 'required|integer',
        'lot_number' => 'permit_empty|max_length[100]',
        'expiry_date' => 'permit_empty|valid_date[Y-m-d]',
        'received_qty' => 'required|integer|greater_than[0]',
        'remaining_qty' => 'required|integer|greater_than_equal_to[0]',
        'unit_cost' => 'permit_empty|decimal|greater_than_equal_to[0]',
        'currency' => 'permit_empty|max_length[10]',
        'source_movement_id' => 'permit_empty|integer',
        'notes' => 'permit_empty|max_length[255]',
    ];

    public function getByInventory(int $clinicId, int $inventoryId, int $limit = 25, int $offset = 0): array
    {
        $balances = $this->balances($clinicId, [$inventoryId]);
        $table = $this->db->escapeIdentifiers($this->db->prefixTable($this->table));
        return $this->db->query(
            "SELECT b.*, x.quantity AS recorded_qty, x.balance_qty, x.unallocated_qty, COUNT(*) OVER () AS batch_count,
                SUM(CASE WHEN x.expiry_date IS NOT NULL THEN COALESCE(x.balance_qty, 0) ELSE 0 END) OVER () AS dated_qty,
                MIN(CASE WHEN x.balance_qty > 0 THEN x.expiry_date END) OVER () AS batch_expiry,
                MIN(CASE WHEN x.balance_qty IS NULL THEN x.expiry_date END) OVER () AS review_expiry
             FROM ($balances) x JOIN $table b ON b.id = x.id AND b.clinic_id = x.clinic_id AND b.inventory_id = x.inventory_id
             ORDER BY CASE WHEN x.balance_qty = 0 THEN 1 ELSE 0 END,
                b.expiry_date IS NULL, b.expiry_date, b.created_at DESC, b.id DESC LIMIT ? OFFSET ?",
            [max(1, $limit), max(0, $offset)]
        )->getResultArray();
    }

    /** Filter only after reconciling every lot. The source may be on any page or change position on save. */
    public function correctionBatch(int $clinicId, int $inventoryId, int $batchId): ?array
    {
        $balances = $this->balances($clinicId, [$inventoryId], correctionLot: $batchId);
        $table = $this->db->escapeIdentifiers($this->db->prefixTable($this->table));
        return $this->db->query(
            "SELECT b.*, x.quantity AS recorded_qty, x.balance_qty, x.verified_depletion
             FROM ($balances) x JOIN $table b ON b.id = x.id AND b.clinic_id = x.clinic_id AND b.inventory_id = x.inventory_id
             WHERE x.id = ?", [$batchId]
        )->getRowArray();
    }

    /** One date per item for each state. Never present an uncertain lot as confirmed expired stock. */
    public function expiryByItem(int $clinicId, array $inventoryIds): array
    {
        if (!$inventoryIds) {
            return [];
        }
        return array_column($this->db->query($this->expirySummary($clinicId, $inventoryIds))->getResultArray(), null, 'inventory_id');
    }

    public function expiryReview(int $clinicId, string $today, bool $counts = false, string $scope = 'expired',
        int $page = 1, int $size = 100, string $search = ''): array
    {
        $inventory = $this->db->escapeIdentifiers($this->db->prefixTable('inventory'));
        $history = !$counts && $scope === 'history';
        [$match, $searchLots] = $search === '' || $counts ? ['', false] : $this->expirySearch($search, $history, $today);
        $pageOnly = $history && !$searchLots;
        $summary = $this->expirySummary($clinicId, null, $pageOnly ? null : $today, $pageOnly);
        $join = "LEFT JOIN ($summary) b ON b.inventory_id = i.id AND b.clinic_id = i.clinic_id";
        $from = "FROM $inventory i $join WHERE i.clinic_id = ?";
        $current = "i.status = 'active' AND i.quantity > 0";

        // An item date is the only evidence for stock without lots. With lots it cannot
        // override their dates or prove expiry of units without a confirmed dated balance.
        $expired = "(b.inventory_id IS NULL AND i.expiry_date < ?) OR b.batch_expiry < ?";
        $review = "(b.dated_qty < i.quantity AND i.expiry_date < ?) OR b.review_expiry < ?";
        if ($counts) {
            return array_map('intval', $this->db->query(
                "SELECT COUNT(CASE WHEN $expired THEN 1 END) AS expired_items,
                        COUNT(CASE WHEN $review THEN 1 END) AS batch_review_items
                 $from AND $current", [$today, $today, $today, $today, $clinicId]
            )->getRowArray());
        }
        $order = 'i.item_name, i.id';
        $fields = 'b.batch_expiry, b.review_expiry, b.depleted_expiry, b.dated_qty';
        $filter = $scope === 'review' ? $review : $expired;
        if ($history) {
            // Any old date qualifies, even on a depleted lot. Classify only the page's
            // lots unless the search itself needs the displayed per-state dates.
            $batches = $this->db->escapeIdentifiers($this->db->prefixTable($this->table));
            $filter = "i.expiry_date < ? OR EXISTS (SELECT 1 FROM $batches past
                WHERE past.clinic_id = i.clinic_id AND past.inventory_id = i.id AND past.expiry_date < ?)";
            $order = "CASE WHEN $current THEN 0 ELSE 1 END, $order";
            if ($pageOnly) {
                $from = "FROM $inventory i WHERE i.clinic_id = ?";
            }
        } else {
            $from .= " AND $current";
        }
        $size = max(1, min(100, $size));
        $offset = min(max(0, $page - 1), intdiv(PHP_INT_MAX, $size)) * $size;
        $params = [$clinicId, $today, $today];
        if ($match !== '') {
            $params[] = $search;
        }
        $columns = $pageOnly ? 'i.id, i.clinic_id' : "i.*, $fields";
        $ranked = "SELECT $columns, COUNT(*) OVER () AS item_count, ROW_NUMBER() OVER (ORDER BY $order) AS item_position
                   $from AND ($filter) $match";
        // Clamp a stale page to the final page using the same snapshot as the count.
        $rows = "SELECT * FROM ($ranked) ranked
                 WHERE item_position > ? OR item_position > item_count - 1 - ((item_count - 1) % ?)
                 ORDER BY item_position LIMIT ?";
        if ($pageOnly) {
            $rows = "WITH expiry_page AS ($rows)
                     SELECT i.*, p.item_count, $fields FROM expiry_page p
                     JOIN $inventory i ON i.id = p.id AND i.clinic_id = p.clinic_id $join ORDER BY p.item_position";
        }
        return $this->db->query($rows, [...$params, $offset, $size, $size])->getResultArray();
    }

    /** Match the localized cells before paging. INSTR keeps % and _ literal. */
    private function expirySearch(string $search, bool $history, string $today): array
    {
        $label = fn(string $key) => $this->db->escape(lang('Inventory.'.$key));
        $choice = static function (string $column, string $prefix, array $values) use ($label): string {
            $sql = "CASE $column";
            foreach ($values as $value) {
                $sql .= " WHEN '$value' THEN " . $label($prefix.ucfirst($value));
            }
            return "$sql ELSE $column END";
        };
        $unit = $choice("COALESCE(i.unit, 'pieces')", 'unit', ['pieces','boxes','bottles','tubes','packs','sets']);
        // Keep the clinic's symbol, spacing and position from the display helper.
        [$prefix, $suffix] = array_map($this->db->escape(...), explode('0.00', formatCurrency(0), 2));
        $cells = ['i.item_name', 'i.description', "COALESCE(i.supplier, '—')", 'i.min_quantity',
            "CONCAT(i.quantity, ' ', $unit)", "CONCAT($prefix, FORMAT(i.unit_price, 2), $suffix)",
            $choice('i.category', 'category', ['medication','equipment','supplies','consumables','other'])];
        if ($history) {
            $status = "COALESCE(NULLIF(i.status, ''), " . $label('unknown') . ')';
            $cells[] = $choice($status, 'status', ['active','inactive','discontinued']);
        }
        $dates = $history
            ? ['itemExpiry'=>'i.expiry_date', 'batchExpiry'=>'b.batch_expiry',
                'batchReviewDate'=>'b.review_expiry', 'depletedBatchExpiry'=>'b.depleted_expiry']
            : ['expiredLabel'=>'CASE WHEN b.inventory_id IS NULL THEN i.expiry_date END',
                'itemExpiryReview'=>'CASE WHEN b.dated_qty < i.quantity THEN i.expiry_date END',
                'batchExpired'=>'b.batch_expiry', 'batchReview'=>'b.review_expiry'];
        $format = match (settings()->get('date_format', 'd/m/Y')) {
            'Y-m-d' => '%Y-%m-%d', 'm/d/Y' => '%m/%d/%Y', default => '%d/%m/%Y',
        };
        $before = $this->db->escape($today);
        $dateText = preg_match('~^[0-9/-]+$~D', $search) || str_contains($search, '·');
        $searchLots = false;
        foreach ($dates as $key=>$date) {
            if (!$dateText && mb_stripos(lang('Inventory.'.$key), $search) === false) {
                continue;
            }
            $searchLots = $searchLots || $key !== 'itemExpiry';
            $cells[] = "CASE WHEN $date < $before THEN CONCAT(" . $label($key) . ", ' · ', DATE_FORMAT($date, '$format')) END";
        }
        return ["AND INSTR(LOWER(CONCAT_WS('\n', " . implode(', ', $cells) . ')), LOWER(?)) > 0', $searchLots];
    }

    /** The item plus its lot summary. A null dated_qty means no lots, zero means no confirmed dated balance. */
    public static function expiryAlerts(array $item, string $today): array
    {
        if (($item['status'] ?? null) !== 'active' || (int) $item['quantity'] <= 0) {
            return [];
        }
        $alerts = [];
        if (!empty($item['expiry_date']) && $item['expiry_date'] < $today) {
            if (!isset($item['dated_qty'])) {
                $alerts['expiry_date'] = 'expiredLabel';
            } elseif ((int) $item['dated_qty'] < (int) $item['quantity']) {
                $alerts['expiry_date'] = 'itemExpiryReview';
            }
        }
        foreach (['batch_expiry'=>'batchExpired', 'review_expiry'=>'batchReview'] as $field=>$label) {
            if (!empty($item[$field]) && $item[$field] < $today) {
                $alerts[$field] = $label;
            }
        }
        return $alerts;
    }

    private function expirySummary(int $clinicId, ?array $inventoryIds, ?string $before = null, bool $pageOnly = false): string
    {
        $balances = $this->balances($clinicId, $inventoryIds, $before, $pageOnly);
        return "SELECT clinic_id, inventory_id, quantity AS recorded_qty,
                    SUM(CASE WHEN expiry_date IS NOT NULL THEN COALESCE(balance_qty, 0) ELSE 0 END) AS dated_qty,
                    MIN(CASE WHEN balance_qty > 0 THEN expiry_date END) AS batch_expiry,
                    MIN(CASE WHEN balance_qty IS NULL THEN expiry_date END) AS review_expiry,
                    MIN(CASE WHEN balance_qty = 0 THEN expiry_date END) AS depleted_expiry
                FROM ($balances) x GROUP BY clinic_id, inventory_id, quantity";
    }

    /**
     * Older edits could skip the ledger. A gap invalidates earlier receipts, even if later totals match.
     * For a sole receipt into empty stock, only inflows before the last unassigned withdrawal can
     * make its source ambiguous. Later additions cannot undo a known withdrawal or refill the lot.
     */
    private function balances(int $clinicId, ?array $inventoryIds, ?string $before = null, bool $pageOnly = false, ?int $correctionLot = null): string
    {
        $active = \App\Libraries\ApiRuntimeContext::getClinicId() ?? session()->get('active_clinic_id');
        if ($clinicId < 1 || ($clinicId !== $active && (string) $clinicId !== $active)) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $table = fn(string $name) => $this->db->escapeIdentifiers($this->db->prefixTable($name));
        $inventory = $table('inventory');
        $batches = $table('inventory_batches');
        $moves = $table('inventory_stock_movements');
        $ids = $inventoryIds === null ? '' : ' AND inventory_id IN (' . implode(',', array_map('intval', $inventoryIds)) . ')';
        if ($pageOnly) {
            $ids = ' AND inventory_id IN (SELECT id FROM expiry_page)';
        }
        // Skip movement histories with no outstanding lots, including on clinic-wide expiry reads.
        $eligible = '';
        if ($before !== null) {
            // Only an earlier item or outstanding lot date can create a current alert.
            // Still reconcile the entire movement chain for each such item.
            $date = $this->db->escape($before);
            $eligible = " AND (expiry_date < $date OR inventory_id IN (
                SELECT id FROM $inventory WHERE clinic_id = $clinicId AND expiry_date < $date
            ))";
        }
        // A zero display balance alone does not prove the lot was consumed.
        $outstanding = $correctionLot === null ? 'remaining_qty > 0' : "(remaining_qty > 0 OR id = $correctionLot)";
        $depletion = $correctionLot === null ? '' : "CASE WHEN b.id = $correctionLot AND b.remaining_qty = 0
                    AND r.id IS NOT NULL AND h.final_qty = i.quantity
                    AND COALESCE(h.last_gap, 0) < r.id AND COALESCE(h.last_unassigned, 0) < r.id
                    AND (SELECT SUM(d.quantity_change) FROM $moves d WHERE d.clinic_id = b.clinic_id
                        AND d.inventory_id = b.inventory_id AND d.batch_id = b.id AND d.id >= r.id) = CASE WHEN r.quantity_before < 0 THEN -r.quantity_before ELSE 0 END
                    THEN 1 ELSE 0 END AS verified_depletion,";
        $chain = "SELECT m.id, m.inventory_id, m.quantity_before, m.quantity_change, m.quantity_after,
                         CASE WHEN m.quantity_change < 0 AND linked.id IS NULL THEN m.id END AS withdrawal,
                         LEAD(m.quantity_before) OVER (PARTITION BY m.inventory_id ORDER BY m.id) AS next_before,
                         MAX(CASE WHEN m.quantity_change >= 0 THEN m.id END) OVER (
                             PARTITION BY m.inventory_id ORDER BY m.id ROWS UNBOUNDED PRECEDING
                         ) AS last_inflow
                  FROM $moves m LEFT JOIN $batches linked ON linked.id = m.batch_id
                      AND linked.inventory_id = m.inventory_id AND linked.clinic_id = m.clinic_id
                  WHERE m.clinic_id = $clinicId AND m.inventory_id IN (
                      SELECT inventory_id FROM $batches WHERE clinic_id = $clinicId $ids AND $outstanding $eligible
                  )";
        $history = "SELECT inventory_id,
                        MAX(CASE WHEN next_before IS NULL THEN quantity_after END) AS final_qty,
                        MAX(CASE WHEN quantity_before + quantity_change <> quantity_after OR quantity_after <> next_before
                            OR quantity_after < 0 THEN id END) AS last_gap,
                        MAX(CASE WHEN (quantity_after = 0 OR quantity_before = 0)
                            AND quantity_before >= 0 AND quantity_after >= 0
                            AND quantity_before + quantity_change = quantity_after THEN id END) AS last_empty,
                        MAX(withdrawal) AS last_unassigned,
                        MAX(CASE WHEN withdrawal IS NOT NULL THEN last_inflow END) AS withdrawal_source
                    FROM ($chain) m GROUP BY inventory_id";
        // A continuous, strictly decreasing run from an empty shelf has exactly one source.
        // Its minimum is the balance at the last unassigned withdrawal. Look that movement
        // up by primary key instead of scanning all movements for each receipt.
        $lots = "SELECT b.id, b.clinic_id, b.inventory_id, b.expiry_date, i.quantity, $depletion
                    CASE
                        WHEN i.quantity <= 0 OR b.remaining_qty = 0 THEN 0
                        WHEN r.id IS NULL OR b.remaining_qty NOT BETWEEN 0 AND b.received_qty THEN NULL
                        WHEN h.last_empty > r.id AND NOT EXISTS (
                            SELECT 1 FROM $moves restored JOIN $moves original
                              ON original.id = restored.reference_id AND original.clinic_id = restored.clinic_id
                              AND original.inventory_id = restored.inventory_id AND original.batch_id = restored.batch_id
                              AND original.id < restored.id AND original.quantity_change < 0
                            WHERE original.id > r.id AND restored.clinic_id = b.clinic_id AND restored.inventory_id = b.inventory_id
                              AND restored.batch_id = b.id AND restored.id >= h.last_empty
                              AND restored.movement_type = 'manual_adjust_in' AND restored.reference_type = 'stock_correction'
                              AND restored.quantity_change BETWEEN 1 AND -original.quantity_change
                        ) THEN 0
                        WHEN h.last_gap >= r.id OR h.final_qty IS NULL OR h.final_qty <> i.quantity THEN NULL
                        WHEN h.last_unassigned > r.id THEN
                            CASE WHEN r.quantity_before <= 0 AND h.withdrawal_source = r.id
                                      AND last_use.quantity_after <= b.remaining_qty THEN last_use.quantity_after END
                        ELSE b.remaining_qty
                    END AS known_qty
                 FROM (SELECT * FROM $batches WHERE clinic_id = $clinicId $ids) b
                 JOIN $inventory i ON i.id = b.inventory_id AND i.clinic_id = b.clinic_id
                 LEFT JOIN $moves r ON r.id = b.source_movement_id AND r.clinic_id = b.clinic_id
                    AND r.inventory_id = b.inventory_id AND r.batch_id = b.id
                    AND r.movement_type = 'receive_stock' AND r.reference_type = 'inventory_receive'
                    AND r.reference_id = b.inventory_id AND r.quantity_change = b.received_qty
                    AND r.quantity_before + r.quantity_change = r.quantity_after
                    AND (r.quantity_before >= 0 OR b.remaining_qty <= r.quantity_after)
                 LEFT JOIN ($history) h ON h.inventory_id = b.inventory_id
                 LEFT JOIN $moves last_use ON last_use.id = h.last_unassigned
                    AND last_use.inventory_id = b.inventory_id AND last_use.clinic_id = b.clinic_id";
        return "SELECT totals.*,
                    CASE WHEN assigned <= quantity OR known_qty = 0 THEN known_qty END AS balance_qty,
                    CASE WHEN assigned <= quantity THEN quantity - assigned ELSE quantity END AS unallocated_qty
                FROM (SELECT lots.*, SUM(COALESCE(known_qty, 0)) OVER (PARTITION BY inventory_id) AS assigned
                      FROM ($lots) lots) totals";
    }
}
