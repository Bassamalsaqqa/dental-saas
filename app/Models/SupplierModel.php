<?php

namespace App\Models;

class SupplierModel extends TenantAwareModel
{
    protected $table = 'suppliers';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $protectFields = true;
    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    protected $allowedFields = [
        'clinic_id',
        'name',
        'contact_person',
        'phone',
        'email',
        'whatsapp',
        'address',
        'notes',
        'is_active',
        'created_by',
    ];

    protected $validationRules = [
        'name' => 'required|min_length[2]|max_length[150]',
        'contact_person' => 'permit_empty|max_length[150]',
        'phone' => 'permit_empty|max_length[50]',
        'email' => 'permit_empty|valid_email|max_length[150]',
        'whatsapp' => 'permit_empty|max_length[50]',
        'address' => 'permit_empty|max_length[255]',
        'notes' => 'permit_empty',
        'is_active' => 'permit_empty|in_list[0,1]',
    ];

    public function lockActiveForBill(int $clinicId, int $supplierId): ?array
    {
        $query = $this->db->table('suppliers')->select('name')
            ->where(['clinic_id'=>$clinicId, 'id'=>$supplierId, 'is_active'=>1])->getCompiledSelect();
        return $this->db->query($query . ' FOR UPDATE NOWAIT')->getRowArray();
    }

    public function getActiveOptionsByClinic(int $clinicId): array
    {
        return $this->where('clinic_id', $clinicId)
            ->where('is_active', 1)
            ->orderBy('name', 'ASC')
            ->findAll();
    }

    public function findByClinicAndName(int $clinicId, string $name): ?array
    {
        return $this->where('clinic_id', $clinicId)
            ->where('name', trim($name))
            ->first();
    }

    public function billsForClinic(int $clinicId, int $supplierId, bool $team = true): array
    {
        $bills = (new \App\Services\FinanceObligationReadService($this->db))->currentSupplierBills($clinicId);
        return $this->db->table('finances f')
            ->select('f.*, b.receipt_count, b.gross, b.settled_total, b.open_balance, b.unavailable, b.last_activity')
            ->join("({$bills}) b", 'b.id = f.id AND b.supplier_id = f.supplier_id', 'inner', false)
            ->where('f.clinic_id', $clinicId)
            ->where($team ? '1=1' : \App\Services\FinanceObligationReadService::NON_SALARY, null, false)
            ->where('f.supplier_id', $supplierId)
            ->orderBy('COALESCE(f.transaction_date, f.paid_date, DATE(f.created_at))', 'DESC', false)
            ->orderBy('f.id', 'DESC')->get()->getResultArray();
    }

    public function getDirectoryDataByClinic(int $clinicId, string $search = '', bool $includeFinance = false): array
    {
        // Include historical items. A preferred supplier may also be the direct supplier.
        // UNION deduplicates each supplier/item pair, keeping other suppliers for the same item.
        $direct = $this->db->table('inventory')
            ->select('supplier_id, id AS inventory_id')
            ->where('clinic_id', $clinicId)
            ->where('supplier_id IS NOT NULL', null, false);
        $linked = $this->db->table('inventory_supplier_links l')
            ->select('l.supplier_id, l.inventory_id')
            ->join('inventory i', 'i.clinic_id = l.clinic_id AND i.id = l.inventory_id', 'inner')
            ->where('l.clinic_id', $clinicId);
        $inventorySummary = $this->db->newQuery()
            ->fromSubquery($direct->union($linked), 'supplier_items')
            ->select('supplier_id, COUNT(*) AS item_count', false)
            ->groupBy('supplier_id')
            ->getCompiledSelect();

        $builder = $this->db->table('suppliers s')
            ->select('
                s.id, s.name, s.whatsapp, s.phone, s.email, s.is_active, s.created_at,
                COALESCE(inv.item_count, 0) AS item_count
            ', false)
            ->join("({$inventorySummary}) inv", 'inv.supplier_id = s.id', 'left', false)
            ->where('s.clinic_id', $clinicId)
            ->orderBy('s.name', 'ASC')
            ->orderBy('s.id', 'ASC');

        if ($includeFinance) {
            $bills = (new \App\Services\FinanceObligationReadService($this->db))->currentSupplierBills($clinicId);
            $summary = "SELECT supplier_id, COUNT(*) bill_count,
                    CASE WHEN COUNT(open_balance)=COUNT(*) THEN SUM(open_balance) END open_balance,
                    MAX(COALESCE(transaction_date, DATE(created_at))) last_activity
                FROM ({$bills}) payable
                WHERE COALESCE(payment_status, '') <> 'cancelled'
                GROUP BY supplier_id";
            $builder->select('COALESCE(fs.bill_count, 0) AS bill_count, fs.last_activity,
                    CASE WHEN fs.supplier_id IS NULL THEN 0 ELSE fs.open_balance END AS open_balance', false)
                ->join("({$summary}) fs", 'fs.supplier_id = s.id', 'left', false);
        }

        if ($search !== '') {
            $builder->groupStart()
                ->like('s.name', $search)
                ->orLike('s.contact_person', $search)
                ->orLike('s.phone', $search)
                ->orLike('s.whatsapp', $search)
                ->orLike('s.email', $search)
                ->groupEnd();
        }

        return $builder->get()->getResultArray();
    }

    public function getDirectoryStatsByClinic(int $clinicId): array
    {
        $total = $this->where('clinic_id', $clinicId)->countAllResults();
        $active = $this->where('clinic_id', $clinicId)->where('is_active', 1)->countAllResults();

        return ['total' => $total, 'active' => $active];
    }
}
