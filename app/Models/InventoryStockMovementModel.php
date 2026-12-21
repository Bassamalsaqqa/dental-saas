<?php

namespace App\Models;

class InventoryStockMovementModel extends TenantAwareModel
{
    protected $table = 'inventory_stock_movements';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $protectFields = true;
    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    protected $allowedFields = [
        'clinic_id',
        'inventory_id',
        'batch_id',
        'movement_type',
        'quantity_change',
        'quantity_before',
        'quantity_after',
        'unit_cost',
        'total_cost',
        'reference_type',
        'reference_id',
        'notes',
        'created_by',
    ];

    protected $validationRules = [
        'inventory_id' => 'required|integer',
        'movement_type' => 'required|max_length[50]',
        'batch_id' => 'permit_empty|integer',
        'quantity_change' => 'required|integer',
        'quantity_before' => 'required|integer|greater_than_equal_to[0]',
        'quantity_after' => 'required|integer|greater_than_equal_to[0]',
        'unit_cost' => 'permit_empty|decimal',
        'total_cost' => 'permit_empty|decimal',
        'reference_type' => 'permit_empty|max_length[50]',
        'reference_id' => 'permit_empty|integer',
        'notes' => 'permit_empty|max_length[255]',
    ];

    /** Called inside the bill transaction before checking for an existing handoff. */
    public function lockReceipt(int $clinicId, int $movementId): bool
    {
        $table = $this->db->escapeIdentifiers($this->db->prefixTable($this->table));
        return $this->db->query(
            "SELECT id FROM {$table} WHERE clinic_id = ? AND id = ?
                AND movement_type = 'receive_stock' AND reference_type = 'inventory_receive' FOR UPDATE",
            [$clinicId, $movementId]
        )->getRowArray() !== null;
    }

    public function findReceipt(int $clinicId, int $movementId, ?int $inventoryId = null): ?array
    {
        if ($clinicId <= 0 || $movementId <= 0) {
            return null;
        }
        if ($inventoryId !== null) {
            $this->select('inventory_batches.lot_number as batch_lot_number, inventory_batches.expiry_date as batch_expiry_date')
                ->join('inventory_batches', 'inventory_batches.id = inventory_stock_movements.batch_id AND inventory_batches.clinic_id = inventory_stock_movements.clinic_id AND inventory_batches.inventory_id = inventory_stock_movements.inventory_id', 'left')
                ->where('inventory_stock_movements.inventory_id', $inventoryId);
        }
        return $this->select('inventory_stock_movements.*, inventory.item_name')
            ->join('inventory', 'inventory.id = inventory_stock_movements.inventory_id AND inventory.clinic_id = inventory_stock_movements.clinic_id')
            ->where('inventory_stock_movements.clinic_id', $clinicId)
            ->where('inventory_stock_movements.id', $movementId)
            ->where('inventory_stock_movements.movement_type', 'receive_stock')
            ->where('inventory_stock_movements.reference_type', 'inventory_receive')
            ->first();
    }

    public function getRecentByInventory(int $clinicId, int $inventoryId, int $limit = 50): array
    {
        return $this->select('inventory_stock_movements.*, users.first_name as actor_first_name, users.last_name as actor_last_name, inventory_batches.id as linked_batch_id, inventory_batches.lot_number as batch_lot_number, inventory_batches.expiry_date as batch_expiry_date')
            ->join('users', 'users.id = inventory_stock_movements.created_by', 'left')
            ->join('inventory_batches', 'inventory_batches.id = inventory_stock_movements.batch_id AND inventory_batches.clinic_id = inventory_stock_movements.clinic_id AND inventory_batches.inventory_id = inventory_stock_movements.inventory_id', 'left')
            ->where('inventory_stock_movements.clinic_id', $clinicId)
            ->where('inventory_stock_movements.inventory_id', $inventoryId)
            ->orderBy('inventory_stock_movements.created_at', 'DESC')
            ->orderBy('inventory_stock_movements.id', 'DESC')
            ->limit($limit)
            ->findAll();
    }

    /** Historical items remain searchable even with no usable stock. */
    public function ledgerItems(int $clinicId, string $term, int $page): array
    {
        $items = (new InventoryModel($this->db))->select('id, item_name')->where('clinic_id', $clinicId);
        if ($term !== '') {
            $items->like('item_name', $term);
        }
        $rows = $items->orderBy('item_name')->orderBy('id')->findAll(6, (max(1, min($page, 100000)) - 1) * 5);
        return [
            'results' => array_map(static fn($row) => [
                'id' => (int) $row['id'], 'text' => $row['item_name'].' · #'.$row['id'],
            ], array_slice($rows, 0, 5)),
            'pagination' => ['more' => count($rows) > 5],
        ];
    }

    public function getLedgerByClinic(int $clinicId, array $filters = []): array
    {
        $limit = max(1, min(200, (int) ($filters['limit'] ?? 100)));
        $builder = $this->select('inventory_stock_movements.*, inventory.item_name, inventory.category, inventory.unit, users.first_name as actor_first_name, users.last_name as actor_last_name, inventory_batches.lot_number as batch_lot_number, inventory_batches.expiry_date as batch_expiry_date')
            ->join('inventory', 'inventory.id = inventory_stock_movements.inventory_id AND inventory.clinic_id = inventory_stock_movements.clinic_id', 'left')
            ->join('users', 'users.id = inventory_stock_movements.created_by', 'left')
            ->join('inventory_batches', 'inventory_batches.id = inventory_stock_movements.batch_id AND inventory_batches.clinic_id = inventory_stock_movements.clinic_id AND inventory_batches.inventory_id = inventory_stock_movements.inventory_id', 'left')
            ->where('inventory_stock_movements.clinic_id', $clinicId);

        if (!empty($filters['movement_type'])) {
            $builder->where('inventory_stock_movements.movement_type', (string) $filters['movement_type']);
        }
        if (!empty($filters['inventory_id'])) {
            $builder->where('inventory_stock_movements.inventory_id', (int) $filters['inventory_id']);
        }
        if (!empty($filters['date_from'])) {
            $builder->where('DATE(inventory_stock_movements.created_at) >=', (string) $filters['date_from']);
        }
        if (!empty($filters['date_to'])) {
            $builder->where('DATE(inventory_stock_movements.created_at) <=', (string) $filters['date_to']);
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $builder->groupStart()
                ->like('inventory.item_name', $q)
                ->orLike('inventory.category', $q)
                ->orLike('inventory_stock_movements.notes', $q)
                ->orLike('inventory_stock_movements.reference_type', $q)
                ->orLike('inventory_batches.lot_number', $q);
            if ($categories = InventoryModel::matchingCategories($q)) {
                $builder->orWhereIn('inventory.category', $categories);
            }
            $builder->groupEnd();
        }

        // countAllResults does not run the model's beforeFind tenant callback.
        $this->enforceTenantScope([]);
        $total = $builder->countAllResults(false);
        $pages = max(1, (int) ceil($total / $limit));
        $page = max(1, min($pages, (int) ($filters['page'] ?? 1)));
        $rows = $builder->orderBy('inventory_stock_movements.created_at', 'DESC')
            ->orderBy('inventory_stock_movements.id', 'DESC')
            ->findAll($limit, ($page - 1) * $limit);
        return compact('rows', 'total', 'pages', 'page', 'limit');
    }
}
