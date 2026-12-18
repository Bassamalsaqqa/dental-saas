<?php

namespace App\Services;

use App\Libraries\ApiRuntimeContext;
use CodeIgniter\Database\BaseConnection;
use App\Models\InventoryStockMovementModel;

class InventoryMovementService
{
    private BaseConnection $db;
    private InventoryStockMovementModel $movementModel;

    public function __construct(?\CodeIgniter\Database\BaseConnection $db = null)
    {
        $this->db = $db ?? db_connect();
        $this->movementModel = new InventoryStockMovementModel($this->db);
    }

    public function requireConnection(BaseConnection $db): void
    {
        if ($this->db !== $db || $this->movementModel->db !== $db) {
            throw new \RuntimeException('Invalid inventory movement transaction.');
        }
    }

    public function record(
        int $clinicId,
        int $inventoryId,
        string $movementType,
        int $quantityChange,
        int $quantityBefore,
        int $quantityAfter,
        ?float $unitCost = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $notes = null,
        ?int $createdBy = null,
        ?int $batchId = null
    ): int {
        if ($createdBy !== InventoryStockService::actor() || $clinicId < 1 || $inventoryId < 1
            || $quantityChange === 0 || $quantityBefore + $quantityChange !== $quantityAfter
            || min($quantityBefore, $quantityAfter) < 0 || max($quantityBefore, $quantityAfter) > 2147483647) {
            throw new \DomainException('Invalid inventory movement.');
        }
        $unitCost = InventoryStockService::unitCost($unitCost);
        $totalCost = round(abs($quantityChange) * $unitCost, 2);
        if ($totalCost > 9999999999.99) {
            throw new \DomainException('Inventory movement cost exceeds the supported range.');
        }

        $this->requireTransaction();
        $active = ApiRuntimeContext::getClinicId() ?? session()->get('active_clinic_id');
        $valid = match ($movementType) {
            'initial_stock' => $quantityBefore === 0 && $quantityChange > 0 && $referenceType === 'inventory_item',
            'receive_stock' => $quantityChange > 0 && $referenceType === 'inventory_receive',
            'manual_adjust_in', 'manual_adjust_out' => ($movementType === 'manual_adjust_in') === ($quantityChange > 0)
                && in_array($referenceType, ['inventory_adjustment', 'inventory_item'], true),
            'usage_consume' => $quantityChange < 0 && $referenceType === 'inventory_usage',
            default => false,
        };
        if (!$valid || $clinicId !== InventoryStockService::integer($active) || $batchId !== null
            || ($movementType === 'usage_consume' ? $referenceId < 1 : $referenceId !== $inventoryId)) {
            throw new \DomainException('Invalid inventory movement reference.');
        }
        $item = (new InventoryStockService($this->db))->lockRow($clinicId, $inventoryId);
        if ((int) $item['quantity'] !== $quantityAfter) {
            throw new \DomainException('Inventory movement does not match stock.');
        }
        if ($movementType === 'usage_consume') {
            $this->requireUsage($clinicId, $referenceId, $inventoryId, -$quantityChange);
        }

        $payload = [
            'clinic_id' => $clinicId,
            'inventory_id' => $inventoryId,
            'batch_id' => $batchId,
            'movement_type' => $movementType,
            'quantity_change' => $quantityChange,
            'quantity_before' => $quantityBefore,
            'quantity_after' => $quantityAfter,
            'unit_cost' => $unitCost,
            'total_cost' => $totalCost,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'notes' => $notes,
            'created_by' => $createdBy,
        ];

        if (!$this->movementModel->insert($payload) || $this->db->affectedRows() !== 1) {
            $rawErrors = $this->movementModel->errors();
            $errorFields = is_array($rawErrors) ? array_keys($rawErrors) : [];
            log_message('error', 'Inventory movement insert failed: event=INVENTORY_MOVEMENT_INSERT_FAILED fields={fields}', [
                'fields' => $errorFields !== [] ? implode(',', $errorFields) : 'none',
            ]);
            throw new \RuntimeException('Failed to record inventory movement.');
        }

        $this->requireTransaction();
        return InventoryStockService::integer($this->movementModel->getInsertID());
    }

    private function requireTransaction(): void
    {
        $this->requireConnection($this->db);
        if ((int) $this->db->transDepth !== 1 || !$this->db->transStatus()) {
            throw new \RuntimeException('Invalid inventory movement transaction.');
        }
    }

    private function requireUsage(int $clinicId, int $usageId, int $itemId, int $quantity): void
    {
        $usage = $this->db->table('inventory_usage')->select('items_used')
            ->where(['clinic_id' => $clinicId, 'id' => $usageId])->get()->getRowArray();
        $lines = json_decode($usage['items_used'] ?? '', true);
        if (is_array($lines) && array_is_list($lines)) {
            foreach ($lines as $line) {
                if (($line['item_id'] ?? null) === $itemId && ($line['quantity_used'] ?? null) === $quantity) {
                    return;
                }
            }
        }
        throw new \DomainException('Inventory movement does not match usage.');
    }
}
