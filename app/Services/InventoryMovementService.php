<?php

namespace App\Services;

use App\Models\InventoryStockMovementModel;

class InventoryMovementService
{
    private InventoryStockMovementModel $movementModel;

    public function __construct(?\CodeIgniter\Database\BaseConnection $db = null)
    {
        $this->movementModel = new InventoryStockMovementModel($db);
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

        if (!$this->movementModel->insert($payload)) {
            $rawErrors = $this->movementModel->errors();
            $errorFields = is_array($rawErrors) ? array_keys($rawErrors) : [];
            log_message('error', 'Inventory movement insert failed: event=INVENTORY_MOVEMENT_INSERT_FAILED fields={fields}', [
                'fields' => $errorFields !== [] ? implode(',', $errorFields) : 'none',
            ]);
            throw new \RuntimeException('Failed to record inventory movement.');
        }

        return InventoryStockService::integer($this->movementModel->getInsertID());
    }
}
