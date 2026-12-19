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
                MIN(CASE WHEN x.balance_qty > 0 THEN x.expiry_date END) OVER () AS batch_expiry,
                MIN(CASE WHEN x.balance_qty IS NULL THEN x.expiry_date END) OVER () AS review_expiry
             FROM ($balances) x JOIN $table b ON b.id = x.id AND b.clinic_id = x.clinic_id AND b.inventory_id = x.inventory_id
             ORDER BY CASE WHEN x.balance_qty = 0 THEN 1 ELSE 0 END,
                b.expiry_date IS NULL, b.expiry_date, b.created_at DESC, b.id DESC LIMIT ? OFFSET ?",
            [max(1, $limit), max(0, $offset)]
        )->getResultArray();
    }

    /** One date per item for each state. Never present an uncertain lot as confirmed expired stock. */
    public function expiryByItem(int $clinicId, array $inventoryIds): array
    {
        if (!$inventoryIds) {
            return [];
        }
        return array_column($this->db->query($this->expirySummary($clinicId, $inventoryIds))->getResultArray(), null, 'inventory_id');
    }

    public function expiryReview(int $clinicId, string $today, bool $counts = false): array
    {
        $inventory = $this->db->escapeIdentifiers($this->db->prefixTable('inventory'));
        $summary = $this->expirySummary($clinicId);
        $from = "FROM $inventory i LEFT JOIN ($summary) b ON b.inventory_id = i.id AND b.clinic_id = i.clinic_id
                 WHERE i.clinic_id = ?";
        if ($counts) {
            return array_map('intval', $this->db->query(
                "SELECT COUNT(CASE WHEN i.expiry_date < ? OR b.batch_expiry < ? THEN 1 END) AS expired_items,
                        COUNT(CASE WHEN b.review_expiry < ? THEN 1 END) AS batch_review_items
                 $from AND i.status = 'active'", [$today, $today, $today, $clinicId]
            )->getRowArray());
        }
        return $this->db->query(
            "SELECT i.*, b.batch_expiry, b.review_expiry $from
             AND (i.expiry_date < ? OR b.batch_expiry < ? OR b.review_expiry < ?) ORDER BY i.item_name, i.id",
            [$clinicId, $today, $today, $today]
        )->getResultArray();
    }

    private function expirySummary(int $clinicId, ?array $inventoryIds = null): string
    {
        $balances = $this->balances($clinicId, $inventoryIds);
        return "SELECT clinic_id, inventory_id, quantity AS recorded_qty,
                    MIN(CASE WHEN balance_qty > 0 THEN expiry_date END) AS batch_expiry,
                    MIN(CASE WHEN balance_qty IS NULL THEN expiry_date END) AS review_expiry
                FROM ($balances) x WHERE expiry_date IS NOT NULL GROUP BY clinic_id, inventory_id, quantity";
    }

    /**
     * Older edits could skip the ledger. A gap invalidates earlier receipts, even if later totals match.
     * For a sole receipt into empty stock, only inflows before the last unassigned withdrawal can
     * make its source ambiguous. Later additions cannot undo a known withdrawal or refill the lot.
     */
    private function balances(int $clinicId, ?array $inventoryIds): string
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
        // Skip movement histories with no outstanding lots, including on clinic-wide expiry reads.
        $chain = "SELECT id, clinic_id, inventory_id, batch_id, quantity_before, quantity_change, quantity_after,
                         LEAD(quantity_before) OVER (PARTITION BY inventory_id ORDER BY id) AS next_before
                  FROM $moves WHERE clinic_id = $clinicId AND inventory_id IN (
                      SELECT inventory_id FROM $batches WHERE clinic_id = $clinicId $ids AND remaining_qty > 0
                  )";
        $history = "SELECT inventory_id,
                        MAX(CASE WHEN next_before IS NULL THEN quantity_after END) AS final_qty,
                        MAX(CASE WHEN quantity_before + quantity_change <> quantity_after OR quantity_after <> next_before
                            OR quantity_before < 0 OR quantity_after < 0 THEN id END) AS last_gap,
                        MAX(CASE WHEN (quantity_after = 0 OR quantity_before = 0)
                            AND quantity_before >= 0 AND quantity_after >= 0
                            AND quantity_before + quantity_change = quantity_after THEN id END) AS last_empty,
                        MAX(CASE WHEN quantity_change < 0 AND (batch_id IS NULL OR NOT EXISTS (
                            SELECT 1 FROM $batches linked WHERE linked.id = m.batch_id
                              AND linked.inventory_id = m.inventory_id AND linked.clinic_id = m.clinic_id
                        )) THEN id END) AS last_unassigned
                    FROM ($chain) m GROUP BY inventory_id";
        $lots = "SELECT b.id, b.clinic_id, b.inventory_id, b.expiry_date, i.quantity,
                    CASE
                        WHEN i.quantity = 0 OR b.remaining_qty = 0 THEN 0
                        WHEN r.id IS NULL OR b.remaining_qty NOT BETWEEN 0 AND b.received_qty THEN NULL
                        WHEN h.last_empty > r.id THEN 0
                        WHEN h.last_gap >= r.id OR h.final_qty IS NULL OR h.final_qty <> i.quantity THEN NULL
                        WHEN h.last_unassigned > r.id THEN
                            CASE WHEN r.quantity_before = 0 THEN (
                                SELECT CASE WHEN MAX(d.quantity_change) < 0 AND MIN(d.quantity_after) <= b.remaining_qty
                                            THEN MIN(d.quantity_after) END
                                FROM $moves d WHERE d.clinic_id = b.clinic_id AND d.inventory_id = b.inventory_id
                                    AND d.id > r.id AND d.id <= h.last_unassigned
                            ) END
                        ELSE b.remaining_qty
                    END AS known_qty
                 FROM (SELECT * FROM $batches WHERE clinic_id = $clinicId $ids) b
                 JOIN $inventory i ON i.id = b.inventory_id AND i.clinic_id = b.clinic_id
                 LEFT JOIN $moves r ON r.id = b.source_movement_id AND r.clinic_id = b.clinic_id
                    AND r.inventory_id = b.inventory_id AND r.batch_id = b.id
                    AND r.movement_type = 'receive_stock' AND r.reference_type = 'inventory_receive'
                    AND r.reference_id = b.inventory_id AND r.quantity_change = b.received_qty
                    AND r.quantity_before + r.quantity_change = r.quantity_after
                 LEFT JOIN ($history) h ON h.inventory_id = b.inventory_id";
        return "SELECT totals.*,
                    CASE WHEN assigned <= quantity OR known_qty = 0 THEN known_qty END AS balance_qty,
                    CASE WHEN assigned <= quantity THEN quantity - assigned ELSE quantity END AS unallocated_qty
                FROM (SELECT lots.*, SUM(COALESCE(known_qty, 0)) OVER (PARTITION BY inventory_id) AS assigned
                      FROM ($lots) lots) totals";
    }
}
