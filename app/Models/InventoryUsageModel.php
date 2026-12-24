<?php

namespace App\Models;

use CodeIgniter\Model;

class InventoryUsageModel extends TenantAwareModel
{
    protected $table = 'inventory_usage';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;
    protected $protectFields = true;
    protected $allowedFields = [
        'clinic_id',
        'treatment_id',
        'usage_date',
        'items_used',
        'total_cost',
        'notes',
        'recorded_by',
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
        'treatment_id' => 'permit_empty|integer',
        'usage_date' => 'required|valid_date',
        'items_used' => 'required',
        'total_cost' => 'required|decimal|greater_than_equal_to[0]',
        'recorded_by' => 'required|integer'
    ];

    protected $validationMessages = [
        'treatment_id' => [
            'required' => 'Treatment ID is required',
            'integer' => 'Treatment ID must be a valid number'
        ],
        'usage_date' => [
            'required' => 'Usage date is required',
            'valid_date' => 'Please provide a valid date'
        ],
        'items_used' => [
            'required' => 'At least one item must be used'
        ],
        'total_cost' => [
            'required' => 'Total cost is required',
            'decimal' => 'Total cost must be a valid number',
            'greater_than_equal_to' => 'Total cost must be greater than or equal to 0'
        ],
        'recorded_by' => [
            'required' => 'Recorded by field is required',
            'integer' => 'Recorded by must be a valid user ID'
        ]
    ];

    protected $skipValidation = false;
    protected $cleanValidationRules = true;

    // Callbacks
    protected $beforeInsert = ['beforeInsert', 'setClinicId'];
    protected $beforeUpdate = ['beforeUpdate'];

    protected function beforeInsert(array $data)
    {
        $data['data']['created_at'] = date('Y-m-d H:i:s');
        return $data;
    }

    protected function beforeUpdate(array $data)
    {
        $data['data']['updated_at'] = date('Y-m-d H:i:s');
        return $data;
    }

    /** Keep the optional foreign key separate from the displayed clinical reference. */
    public function historyQuery(int $clinic)
    {
        return $this->db->table('inventory_usage')
            ->join('treatments', 'treatments.id = inventory_usage.treatment_id AND treatments.clinic_id = inventory_usage.clinic_id AND treatments.deleted_at IS NULL', 'left')
            ->join('patients', 'patients.id = treatments.patient_id AND patients.clinic_id = inventory_usage.clinic_id AND patients.deleted_at IS NULL', 'left')
            ->join('users', 'users.id = inventory_usage.recorded_by', 'left')
            ->select('inventory_usage.*, treatments.treatment_name, treatments.treatment_id AS treatment_reference,
                patients.id AS linked_patient, patients.first_name, patients.last_name,
                users.first_name AS recorded_by_name, users.last_name AS recorder_last_name')
            ->where('inventory_usage.clinic_id', $clinic);
    }

    public function historyRecord(int $clinic, int $id, bool $finance): ?array
    {
        $row = $this->historyQuery($clinic)->where('inventory_usage.id', $id)->get()->getRowArray();
        return $row ? $this->historyEvidence($clinic, [$row], $finance)[0] : null;
    }

    /**
     * Single-pass COGS provenance join shared by Finance::show() and MoneyTrailService.
     * Caller must alias inventory_usage as `iu` and left/inner join treatments as `t`.
     */
    public static function attachCostUnit($builder, string $financesTable = 'finances', bool $hasDeletedAt = false)
    {
        $deletedGuard = $hasDeletedAt ? 'AND cogs.deleted_at IS NULL ' : '';
        return $builder
            ->select("CASE WHEN cogs.expense_category = 'inventory_cogs'
                {$deletedGuard}AND iu.total_cost > 0
                AND cogs.amount_original = iu.total_cost AND cogs.amount = iu.total_cost
                AND cogs.exchange_rate = 1 AND cogs.transaction_date = iu.usage_date
                AND cogs.discount_amount = 0 AND cogs.tax_amount = 0
                AND cogs.payment_status = 'paid' AND cogs.amount_paid = iu.total_cost
                AND cogs.balance_due = 0
                AND ((iu.treatment_id IS NULL AND cogs.patient_id IS NULL)
                    OR (iu.treatment_id IS NOT NULL AND t.patient_id IS NOT NULL AND cogs.patient_id = t.patient_id))
                THEN cogs.currency END AS cost_unit", false)
            ->join(
                'finances cogs',
                "cogs.clinic_id = iu.clinic_id
                AND cogs.source_entity_type = 'inventory_usage'
                AND cogs.source_entity_id = iu.id
                AND cogs.transaction_type = 'expense'
                AND NOT EXISTS (SELECT 1 FROM {$financesTable} other_cost
                    WHERE other_cost.clinic_id = iu.clinic_id
                    AND other_cost.source_entity_type = 'inventory_usage'
                    AND other_cost.source_entity_id = iu.id
                    AND other_cost.transaction_type = 'expense' AND other_cost.id <> cogs.id)",
                'left',
                false
            );
    }

    /** One bounded page. Only the COGS writer's matching 1:1 booking identifies source units. */
    public function historyEvidence(int $clinic, array $rows, bool $finance): array
    {
        if (!$rows) return [];
        $entries = [];
        $query = $this->db->table('finances')
            ->select('id, source_entity_id, source_entity_type, transaction_type, expense_category, currency,
                amount, amount_original, exchange_rate, transaction_date, patient_id, deleted_at')
            ->where(['clinic_id' => $clinic, 'source_entity_type' => 'inventory_usage'])
            ->whereIn('source_entity_id', array_column($rows, 'id'));
        foreach ($query->get()->getResultArray() as $entry) {
            $entries[$entry['source_entity_id']][] = $entry;
        }
        foreach ($rows as &$row) {
            $linked = $row['treatment_id'] !== null;
            if (!$row['linked_patient']) {
                $row['treatment_reference'] = null;
                $row['treatment_name'] = lang($linked ? 'Inventory.unavailableTreatment' : 'Inventory.unlinkedTreatment');
            }
            $matches = $entries[$row['id']] ?? [];
            $row['cost_currency'] = null;
            $entry = $matches[0] ?? null;
            if (count($matches) !== 1 || $entry['deleted_at'] !== null
                || $entry['source_entity_type'] !== 'inventory_usage' || $entry['transaction_type'] !== 'expense'
                || $entry['expense_category'] !== 'inventory_cogs' || ($linked && !$row['linked_patient'])
                || $entry['patient_id'] !== $row['linked_patient']) {
                continue;
            }
            if ($finance) $row['finance_entry_id'] = $entry['id'];
            if ($entry['transaction_date'] === $row['usage_date'] && (float) $entry['exchange_rate'] === 1.0
                && (float) $row['total_cost'] > 0 && (float) $entry['amount'] === (float) $row['total_cost']
                && (float) $entry['amount_original'] === (float) $row['total_cost']
                && preg_match('/^[A-Z]{3}$/D', (string) $entry['currency'])) {
                $row['cost_currency'] = $entry['currency'];
            }
        }
        return $rows;
    }

    // Custom methods
    public function getUsageByTreatment($treatmentId)
    {
        return $this->where('treatment_id', $treatmentId)
            ->orderBy('usage_date', 'DESC')
            ->findAll();
    }

    public function getUsageByDateRange($startDate, $endDate)
    {
        return $this->where('usage_date >=', $startDate)
            ->where('usage_date <=', $endDate)
            ->orderBy('usage_date', 'DESC')
            ->findAll();
    }

    public function getUsageByItem($itemId)
    {
        return $this->where('JSON_CONTAINS(items_used, \'{"item_id":' . $itemId . '}\')')
            ->orderBy('usage_date', 'DESC')
            ->findAll();
    }

    public function getTotalUsageCost($startDate = null, $endDate = null)
    {
        $query = $this->selectSum('total_cost');
        
        if ($startDate) {
            $query->where('usage_date >=', $startDate);
        }
        
        if ($endDate) {
            $query->where('usage_date <=', $endDate);
        }
        
        $result = $query->first();
        return $result['total_cost'] ?? 0;
    }

    public function getMostUsedItems($limit = 10)
    {
        // This would require a more complex query to parse JSON
        // For now, return recent usage records
        return $this->orderBy('total_cost', 'DESC')
            ->limit($limit)
            ->findAll();
    }

    public function getUsageStats($startDate = null, $endDate = null)
    {
        $query = $this;
        
        if ($startDate) {
            $query->where('usage_date >=', $startDate);
        }
        
        if ($endDate) {
            $query->where('usage_date <=', $endDate);
        }
        
        return [
            'total_records' => $query->countAllResults(false),
            'total_cost' => $query->selectSum('total_cost')->first()['total_cost'] ?? 0,
            'average_cost' => $query->selectAvg('total_cost')->first()['total_cost'] ?? 0
        ];
    }
}
