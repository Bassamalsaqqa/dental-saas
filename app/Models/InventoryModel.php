<?php

namespace App\Models;

use CodeIgniter\Model;

class InventoryModel extends TenantAwareModel
{
    protected $table = 'inventory';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false; // Temporarily disabled until database is updated
    protected $protectFields = true;
    protected $allowedFields = [
        'clinic_id',
        'item_name',
        'category',
        'description',
        'quantity',
        'min_quantity',
        'unit_price',
        'unit',
        'supplier',
        'supplier_id',
        'purchase_date',
        'expiry_date',
        'location',
        'notes',
        'status',
        'created_by',
        'created_at',
        'updated_at'
    ];

    // Dates
    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    // Validation
    protected $validationRules = [
        'item_name' => 'required|min_length[2]|max_length[100]',
        'category' => 'required|in_list[medication,equipment,supplies,consumables,other]',
        'description' => 'permit_empty|max_length[500]',
        'quantity' => 'required|integer|greater_than_equal_to[0]',
        'min_quantity' => 'required|integer|greater_than_equal_to[0]',
        'unit_price' => 'required|decimal|greater_than_equal_to[0]',
        'unit' => 'permit_empty|in_list[pieces,boxes,bottles,tubes,packs,sets]',
        'supplier' => 'permit_empty|max_length[100]',
        'supplier_id' => 'permit_empty|integer',
        'purchase_date' => 'permit_empty|valid_date',
        'expiry_date' => 'permit_empty|valid_date',
        'location' => 'permit_empty|max_length[100]',
        'notes' => 'permit_empty|max_length[500]',
        'status' => 'required|in_list[active,inactive,discontinued]',
    ];

    protected $validationMessages = [
        'item_name' => [
            'required' => 'Item name is required',
            'min_length' => 'Item name must be at least 2 characters long',
            'max_length' => 'Item name cannot exceed 100 characters'
        ],
        'category' => [
            'required' => 'Category is required',
            'in_list' => 'Invalid category'
        ],
        'quantity' => [
            'required' => 'Quantity is required',
            'integer' => 'Quantity must be a valid number',
            'greater_than_equal_to' => 'Quantity cannot be negative'
        ],
        'min_quantity' => [
            'required' => 'Minimum quantity is required',
            'integer' => 'Minimum quantity must be a valid number',
            'greater_than_equal_to' => 'Minimum quantity cannot be negative'
        ],
        'unit_price' => [
            'required' => 'Unit price is required',
            'decimal' => 'Unit price must be a valid decimal number',
            'greater_than_equal_to' => 'Unit price cannot be negative'
        ],
        'status' => [
            'required' => 'Status is required',
            'in_list' => 'Invalid status'
        ]
    ];

    protected $skipValidation = false;
    protected $cleanValidationRules = true;

    // Callbacks
    protected $allowCallbacks = true;
    protected $beforeInsert = ['setClinicId'];
    protected $afterInsert = [];
    protected $beforeUpdate = [];
    protected $afterUpdate = [];
    protected $afterFind = [];
    protected $beforeDelete = [];
    protected $afterDelete = [];

    public static function categoryLabels(?string $locale = null): array
    {
        $labels = [];
        foreach (['medication', 'equipment', 'supplies', 'consumables', 'other'] as $key) {
            $labels[$key] = lang('Inventory.category'.ucfirst($key), [], $locale);
        }
        return $labels;
    }

    public static function matchingCategories(string $term): array
    {
        $matches = [];
        foreach (['en', 'ar'] as $locale) {
            foreach (self::categoryLabels($locale) as $key => $label) {
                if ($term !== '' && mb_stripos($label, $term) !== false) {
                    $matches[$key] = true;
                }
            }
        }
        return array_keys($matches);
    }

    /** Read the item and latest movement ID together, even when two movements cancel out. */
    public function forReview(int $clinicId, int $id): ?array
    {
        $latest = $this->db->table('inventory_stock_movements')->selectMax('id')
            ->where('clinic_id', $clinicId)->where('inventory_id', $id);
        return $this->select('inventory.*, users.first_name as creator_first_name, users.last_name as creator_last_name')
            ->selectSubquery($latest, 'latest_movement_id')
            ->join('users', 'users.id = inventory.created_by', 'left')
            ->where('inventory.clinic_id', $clinicId)->where('inventory.id', $id)->first();
    }

    private function catalogueQuery($clinicId, $searchValue)
    {
        $builder = $this->where('clinic_id', $clinicId);
        if ($searchValue !== null && $searchValue !== '') {
            $builder->groupStart()
                ->like('item_name', $searchValue)
                ->orLike('category', $searchValue)
                ->orLike('supplier', $searchValue)
                ->orLike('description', $searchValue);
            if ($categories = self::matchingCategories($searchValue)) {
                $builder->orWhereIn('category', $categories);
            }
            $builder->groupEnd();
        }
        return $builder;
    }

    public function countInventoryByClinic($clinicId, $searchValue = null)
    {
        return $this->catalogueQuery($clinicId, $searchValue)->countAllResults();
    }

    public function getInventoryByClinic($clinicId, $limit = 10, $offset = 0, $searchValue = null, $orderColumn = 'id', $orderDir = 'asc')
    {
        $builder = $this->catalogueQuery($clinicId, $searchValue);
        $builder->orderBy($orderColumn, $orderDir);
        if ($orderColumn !== 'id') {
            $builder->orderBy('id', $orderDir);
        }

        return $builder->limit($limit, $offset)->findAll();
    }

    public function searchInventoryByClinic($clinicId, $searchTerm = null, $limit = 20, $category = null)
    {
        $builder = $this->where('clinic_id', $clinicId)
                        ->where('status', 'active');

        if ($category) {
            $builder->where('category', $category);
        }

        if (!empty($searchTerm)) {
            $builder->groupStart()
                ->like('item_name', $searchTerm)
                ->orLike('description', $searchTerm)
                ->orLike('category', $searchTerm)
                ->orLike('supplier', $searchTerm)
            ->groupEnd();
        }

        return $builder->orderBy('item_name', 'ASC')
            ->limit($limit)
            ->findAll();
    }

    public function getInventoryWithStats()
    {
        return $this->select('inventory.*, 
                            CASE 
                                WHEN quantity <= 0 THEN "out_of_stock"
                                WHEN quantity <= min_quantity THEN "low_stock"
                                WHEN expiry_date < CURDATE() THEN "expired"
                                ELSE "in_stock"
                            END as stock_status')
                    ->orderBy('item_name', 'ASC')
                    ->findAll();
    }

    public function getLowStockItems()
    {
        return $this->where('quantity <= min_quantity', null, false)
                    ->where('status', 'active')
                    ->orderBy('quantity', 'ASC')
                    ->findAll();
    }

    public function getOutOfStockItems()
    {
        return $this->where('quantity <=', 0)
                    ->where('status', 'active')
                    ->orderBy('item_name', 'ASC')
                    ->findAll();
    }

    public function getExpiredItems()
    {
        return $this->where('expiry_date <', date('Y-m-d'))
                    ->where('status', 'active')
                    ->orderBy('expiry_date', 'ASC')
                    ->findAll();
    }

    public function getExpiringItems($days = 30)
    {
        $expiryDate = date('Y-m-d', strtotime("+{$days} days"));
        return $this->where('expiry_date <=', $expiryDate)
                    ->where('expiry_date >=', date('Y-m-d'))
                    ->where('status', 'active')
                    ->orderBy('expiry_date', 'ASC')
                    ->findAll();
    }

    /** Same registry counters in one clinic-scoped aggregate, without loading stock rows. */
    public function getListStatsByClinic(int $clinicId): array
    {
        if ($clinicId <= 0) { throw new \DomainException('Active clinic required.'); }
        $row = $this->db->table($this->table)->select("COUNT(*) AS total_items,
            COALESCE(SUM(status='active' AND quantity>0),0) AS in_stock_items,
            COALESCE(SUM(status='active' AND quantity<=min_quantity),0) AS low_stock_items,
            COALESCE(SUM(status='active' AND quantity<=0),0) AS out_of_stock_items", false)
            ->where('clinic_id', $clinicId)->get()->getRowArray();
        return array_map('intval', $row);
    }

    public function getInventoryStats()
    {
        return [
            'total_items' => $this->countAllResults(),
            'active_items' => $this->where('status', 'active')->countAllResults(),
            'low_stock_items' => $this->where('quantity <= min_quantity', null, false)->where('status', 'active')->countAllResults(),
            'out_of_stock_items' => $this->where('quantity <=', 0)->where('status', 'active')->countAllResults(),
            'expired_items' => $this->where('expiry_date <', date('Y-m-d'))->where('status', 'active')->countAllResults(),
            'total_value' => $this->selectSum('quantity * unit_price')->where('status', 'active')->first()['quantity * unit_price'] ?? 0,
        ];
    }

    public function getCategoryStats()
    {
        return $this->select('category, COUNT(*) as count, SUM(quantity * unit_price) as total_value')
                    ->where('status', 'active')
                    ->groupBy('category')
                    ->orderBy('count', 'DESC')
                    ->findAll();
    }

    public function getSupplierStats()
    {
        return $this->select('supplier, COUNT(*) as count, SUM(quantity * unit_price) as total_value')
                    ->where('status', 'active')
                    ->where('supplier IS NOT NULL')
                    ->groupBy('supplier')
                    ->orderBy('count', 'DESC')
                    ->findAll();
    }

    public function searchInventory($searchTerm)
    {
        return $this->groupStart()
                    ->like('item_name', $searchTerm)
                    ->orLike('description', $searchTerm)
                    ->orLike('category', $searchTerm)
                    ->orLike('supplier', $searchTerm)
                    ->orLike('location', $searchTerm)
                    ->groupEnd()
                    ->orderBy('item_name', 'ASC')
                    ->findAll();
    }

    public function getInventoryByCategory($category)
    {
        return $this->where('category', $category)
                    ->where('status', 'active')
                    ->orderBy('item_name', 'ASC')
                    ->findAll();
    }

    public function getInventoryByLocation($location)
    {
        return $this->where('location', $location)
                    ->where('status', 'active')
                    ->orderBy('item_name', 'ASC')
                    ->findAll();
    }

    public function adjustQuantity($id, $adjustment, $type = 'add')
    {
        $clinicId = (int) (\App\Libraries\ApiRuntimeContext::getClinicId() ?: session()->get('active_clinic_id'));
        try {
            (new \App\Services\InventoryStockService())->adjust($clinicId, $id, $adjustment, (string) $type, 'Manual adjustment', (int) session()->get('user_id') ?: null);
            return true;
        } catch (\Throwable $e) {
            log_message('error', 'INVENTORY_ADJUSTMENT_FAILED');
            return false;
        }
    }

    public function getMonthlyInventoryValue($year = null)
    {
        if (!$year) {
            $year = date('Y');
        }

        // This would need to be implemented based on your inventory tracking system
        // For now, return current month's data
        return [
            'month' => date('M Y'),
            'value' => $this->selectSum('quantity * unit_price')->where('status', 'active')->first()['quantity * unit_price'] ?? 0
        ];
    }

    public function getTopSellingItems($limit = 10)
    {
        // This would need to be implemented based on your sales/usage tracking
        // For now, return items with lowest quantity (assuming they're being used)
        return $this->where('status', 'active')
                    ->orderBy('quantity', 'ASC')
                    ->limit($limit)
                    ->findAll();
    }

    public function getInventoryAlerts()
    {
        $alerts = [];

        // Low stock alerts
        $lowStock = $this->where('quantity <= min_quantity', null, false)
                         ->where('status', 'active')
                         ->findAll();
        
        foreach ($lowStock as $item) {
            $alerts[] = [
                'type' => 'low_stock',
                'item' => $item['item_name'],
                'current_quantity' => $item['quantity'],
                'min_quantity' => $item['min_quantity'],
                'message' => "Low stock alert: {$item['item_name']} has {$item['quantity']} units remaining (minimum: {$item['min_quantity']})"
            ];
        }

        // Expired items alerts
        $expired = $this->where('expiry_date <', date('Y-m-d'))
                        ->where('status', 'active')
                        ->findAll();
        
        foreach ($expired as $item) {
            $alerts[] = [
                'type' => 'expired',
                'item' => $item['item_name'],
                'expiry_date' => $item['expiry_date'],
                'message' => "Expired item: {$item['item_name']} expired on {$item['expiry_date']}"
            ];
        }

        // Expiring soon alerts
        $expiringSoon = $this->where('expiry_date <=', date('Y-m-d', strtotime('+30 days')))
                             ->where('expiry_date >=', date('Y-m-d'))
                             ->where('status', 'active')
                             ->findAll();
        
        foreach ($expiringSoon as $item) {
            $alerts[] = [
                'type' => 'expiring_soon',
                'item' => $item['item_name'],
                'expiry_date' => $item['expiry_date'],
                'message' => "Expiring soon: {$item['item_name']} expires on {$item['expiry_date']}"
            ];
        }

        return $alerts;
    }
}
