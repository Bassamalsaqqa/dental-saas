<?php

namespace App\Services;

use App\Libraries\ApiRuntimeContext;
use CodeIgniter\Database\BaseConnection;
use App\Models\InventoryStockMovementModel;
use App\Models\InventoryBatchModel;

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

    public static function validSource(string $movementType, string $referenceType, int $quantityChange, int $quantityBefore, int $quantityAfter): bool
    {
        if (!$quantityChange || $quantityBefore + $quantityChange !== $quantityAfter
            || min($quantityBefore, $quantityAfter) < -2147483648 || max($quantityBefore, $quantityAfter) > 2147483647
            || ($quantityAfter < 0 && $quantityChange < 0 && $movementType !== 'usage_consume')) {
            return false;
        }
        return match ($movementType) {
            'initial_stock' => $quantityBefore === 0 && $quantityChange > 0 && $referenceType === 'inventory_item',
            'receive_stock' => $quantityChange > 0 && $referenceType === 'inventory_receive',
            'manual_adjust_in', 'manual_adjust_out' => ($movementType === 'manual_adjust_in') === ($quantityChange > 0)
                && in_array($referenceType, ['inventory_adjustment', 'inventory_item'], true),
            'usage_consume' => $quantityChange < 0 && $referenceType === 'inventory_usage',
            default => false,
        };
    }

    /** Assign spare cents to the first units once, even across several withdrawals. */
    private static function portion(int $cents, int $units, int $offset, int $quantity): float
    {
        $extra = max(0, $cents % $units - $offset);
        return (intdiv($cents, $units) * $quantity + min($quantity, $extra)) / 100;
    }

    /** Caller holds the inventory row lock. Mixed or repriced stock retains its catalogue basis. */
    public function withdrawalCost(int $clinic, int $item, int $before, int $quantity, float $unit, ?array $correction = null): float
    {
        $estimated = $correction['cost'] ?? round($unit * $quantity, 2);
        if ($before <= 0) return $estimated;
        $scope = ['clinic_id'=>$clinic, 'inventory_id'=>$item];
        $receipt = $this->db->table('inventory_stock_movements')
            ->select('id, movement_type, quantity_before, quantity_change, unit_cost, total_cost')
            ->where($scope)->where('quantity_change >', 0)
            ->groupStart()->where('reference_type !=', 'stock_correction')->orWhere('reference_type', null)->groupEnd()
            ->orderBy('id', 'DESC')->get(1)->getRowArray();
        if (!$receipt || ($correction && (int) $receipt['id'] !== $correction['id']) || $receipt['movement_type'] !== 'receive_stock' || (int) $receipt['quantity_before'] !== 0
            || (float) $receipt['unit_cost'] !== $unit || !isset($receipt['total_cost'])) return $estimated;

        $units = (int) $receipt['quantity_change'];
        $cents = InvoiceCorrectionMoney::nonNegative($receipt['total_cost']);
        if ($before > $units || $cents === (int) round($unit * 100) * $units) return $estimated;
        $spent = $this->db->table('inventory_stock_movements')->selectSum('quantity_change')
            ->select('COUNT(*) - COUNT(total_cost) AS missing, SUM(CASE WHEN quantity_change < 0 THEN total_cost ELSE -total_cost END) AS cost,
                MIN(CASE WHEN quantity_change > 0 THEN COALESCE(reference_id, 0) END) AS restored', false)
            ->where($scope)->where('id >', $receipt['id'])->get()->getRowArray();
        if ($spent['missing'] || ($spent['restored'] !== null && $spent['restored'] <= $receipt['id'])
            || $units + (int) $spent['quantity_change'] !== $before) return $estimated;
        $remaining = $cents - InvoiceCorrectionMoney::cents($spent['cost'] ?? '0.00');
        if ($remaining < 0) throw new \DomainException(lang('Inventory.usagePriceInvalid'));
        return self::portion($remaining, $before, 0, min($quantity, $before)) + round(max(0, $quantity - $before) * $unit, 2);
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
        ?int $batchId = null,
        ?int $purchaseCents = null
    ): int {
        if ($createdBy !== InventoryStockService::actor() || $clinicId < 1 || $inventoryId < 1
            || !self::validSource($movementType, (string) $referenceType, $quantityChange, $quantityBefore, $quantityAfter)) {
            throw new \DomainException('Invalid inventory movement.');
        }
        $unitCost = InventoryStockService::unitCost($unitCost);
        if ($purchaseCents !== null && ($movementType !== 'receive_stock' || $purchaseCents <= 0)) {
            throw new \DomainException('Invalid purchase amount.');
        }
        $totalCost = $purchaseCents === null ? round(abs($quantityChange) * $unitCost, 2)
            : InvoiceCorrectionMoney::decimal($purchaseCents);
        if ($totalCost > 9999999999.99) {
            throw new \DomainException('Inventory movement cost exceeds the supported range.');
        }

        $this->requireTransaction();
        $active = ApiRuntimeContext::getClinicId() ?? session()->get('active_clinic_id');
        if ($clinicId !== InventoryStockService::integer($active) || $batchId !== null
            || ($movementType === 'usage_consume' ? $referenceId < 1 : $referenceId !== $inventoryId)) {
            throw new \DomainException('Invalid inventory movement reference.');
        }
        $item = (new InventoryStockService($this->db))->lockRow($clinicId, $inventoryId);
        if ((int) $item['quantity'] !== $quantityAfter) {
            throw new \DomainException('Inventory movement does not match stock.');
        }
        if ($movementType === 'usage_consume') {
            $line = $this->requireUsage($clinicId, $referenceId, $inventoryId, -$quantityChange);
            if (isset($line['total_cost'])) $totalCost = $line['total_cost'];
        }
        if ($quantityChange < 0 && $quantityAfter >= 0) {
            $batchId = $this->soleBatch($clinicId, $inventoryId, $quantityBefore);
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

        $movementId = $this->insertMovement($payload);
        if ($batchId !== null || $quantityAfter <= 0) {
            // At zero no lot can still have stock. A mixed withdrawal still has no single batch ID.
            $balances = $this->db->table('inventory_batches')->where([
                'clinic_id' => $clinicId, 'inventory_id' => $inventoryId,
            ]);
            if ($batchId !== null) {
                $balances->where(['id' => $batchId, 'remaining_qty' => $quantityBefore]);
            } else {
                $balances->where('remaining_qty >', 0);
            }
            if (!$balances->update(['remaining_qty' => max(0, $quantityAfter), 'updated_at' => date('Y-m-d H:i:s')])
                || ($batchId !== null && $this->db->affectedRows() !== 1)) {
                throw new \RuntimeException('Inventory batch update failed.');
            }
        }
        $this->requireTransaction();
        return $movementId;
    }

    private function insertMovement(array $payload): int
    {
        if (!$this->movementModel->insert($payload) || $this->db->affectedRows() !== 1) {
            $rawErrors = $this->movementModel->errors();
            $errorFields = is_array($rawErrors) ? array_keys($rawErrors) : [];
            log_message('error', 'Inventory movement insert failed: event=INVENTORY_MOVEMENT_INSERT_FAILED fields={fields}', [
                'fields' => $errorFields !== [] ? implode(',', $errorFields) : 'none',
            ]);
            throw new \RuntimeException('Failed to record inventory movement.');
        }

        return InventoryStockService::integer($this->movementModel->getInsertID());
    }

    public function correct(int $clinicId, int $id, array $input): array
    {
        $stock = new InventoryStockService($this->db);
        return $stock->transaction($clinicId, function () use ($stock, $clinicId, $id, $input) {
            $item = $stock->lockReviewedRow($clinicId, $id, $input['record_revision'] ?? null);
            $sourceId = InventoryStockService::integer($input['source_movement_id'] ?? null);
            $review = (new InventoryCorrection($this->db))->review($item, $sourceId);
            $quantity = InventoryStockService::integer($input['adjustment'] ?? null);
            $code = $input['correction_reason'] ?? null;
            $note = is_string($input['reason'] ?? '') ? trim($input['reason'] ?? '') : null;
            if (!$review) {
                throw new \DomainException(lang('StockCorrection.blocked'));
            }
            $invalidKey = InventoryCorrection::invalidInputKey($review, $quantity, $code, $note);
            if ($invalidKey !== null) {
                throw new \DomainException(lang('StockCorrection.'.$invalidKey));
            }
            $source = $review['source'];
            $reason = lang('StockCorrection.'.$code).($note === '' ? '' : ' · '.$note);
            $delta = (int) $source['quantity_change'] > 0 ? -$quantity : $quantity;
            $after = (int) $item['quantity'] + $delta;
            $this->requireTransaction();
            if ($source['movement_type'] === 'usage_consume') {
                $this->requireUsage($clinicId, (int) $source['reference_id'], $id, -(int) $source['quantity_change']);
            }
            $cost = InventoryStockService::unitCost($source['unit_cost']);
            $total = round($quantity * $cost, 2);
            if (isset($source['total_cost'])) {
                $total = self::portion(InvoiceCorrectionMoney::nonNegative($source['total_cost']),
                    abs((int) $source['quantity_change']), $review['corrected'], $quantity);
            }
            if ($source['movement_type'] === 'receive_stock') {
                $total = $this->withdrawalCost($clinicId, $id, (int) $item['quantity'], $quantity, $cost,
                    ['id'=>(int) $source['id'], 'cost'=>$total]);
            }
            if ($total > 9999999999.99) {
                throw new \DomainException(lang('StockCorrection.blocked'));
            }
            $stock->writeQuantity($clinicId, $item, $after);
            $movement = $this->insertMovement([
                'clinic_id'=>$clinicId, 'inventory_id'=>$id, 'batch_id'=>$source['batch_id'],
                'movement_type'=>$delta > 0 ? 'manual_adjust_in' : 'manual_adjust_out',
                'quantity_before'=>(int) $item['quantity'], 'quantity_change'=>$delta, 'quantity_after'=>$after,
                'unit_cost'=>$cost, 'total_cost'=>$total, 'reference_type'=>'stock_correction',
                'reference_id'=>$sourceId, 'notes'=>$reason, 'created_by'=>InventoryStockService::actor(),
            ]);
            if ($source['batch_id'] !== null) {
                $batch = $review['batch'];
                $remaining = (int) $batch['remaining_qty'] + $delta;
                $ok = $this->db->table('inventory_batches')->where([
                    'clinic_id'=>$clinicId, 'inventory_id'=>$id, 'id'=>$batch['id'], 'remaining_qty'=>$batch['remaining_qty'],
                ])->update(['remaining_qty'=>$remaining, 'updated_at'=>date('Y-m-d H:i:s')]);
                if (!$ok || $this->db->affectedRows() !== 1) {
                    throw new \RuntimeException('Inventory batch changed.');
                }
                // Legacy unassigned withdrawals can cap a lot below its stored quantity.
                if ($remaining > 0) {
                    $updated = (new InventoryBatchModel($this->db))->correctionBatch($clinicId, $id, (int) $batch['id']);
                    if ((int) ($updated['balance_qty'] ?? -1) !== $remaining) {
                        throw new \DomainException(lang('StockCorrection.blocked'));
                    }
                }
            }
            $this->requireTransaction();
            return [
                'movement_id' => $movement,
                'new_quantity' => $after,
                'delta' => $delta,
                'reason' => $reason,
                'correction_reason' => $code,
                'quantity_only' => true,
                'reentry_required' => InventoryCorrection::requiresReentry($code),
                'unit_cost' => $cost,
                'total_cost' => $total,
            ];
        });
    }

    /** Under the stock lock, follow only an uninterrupted chain from one receipt into empty stock. */
    private function soleBatch(int $clinicId, int $inventoryId, int $before): ?int
    {
        $moves = $this->db->escapeIdentifiers($this->db->prefixTable('inventory_stock_movements'));
        $batches = $this->db->escapeIdentifiers($this->db->prefixTable('inventory_batches'));
        $query = $this->db->query(
            "SELECT r.id AS receipt_id, b.id AS batch_id
             FROM $moves m
             LEFT JOIN $batches b ON b.clinic_id = m.clinic_id AND b.inventory_id = m.inventory_id
                AND b.id = m.batch_id AND b.remaining_qty = m.quantity_after AND b.remaining_qty = ?
             LEFT JOIN $moves r ON r.id = b.source_movement_id AND r.clinic_id = b.clinic_id
                AND r.inventory_id = b.inventory_id AND r.batch_id = b.id
                AND r.movement_type = 'receive_stock' AND r.reference_type = 'inventory_receive'
                AND r.reference_id = b.inventory_id AND r.quantity_before <= 0
                AND r.quantity_change = b.received_qty AND r.quantity_after = r.quantity_before + b.received_qty
                AND r.id <= m.id AND b.remaining_qty <= r.quantity_after
                AND NOT EXISTS (
                    SELECT 1 FROM $moves d
                    WHERE d.clinic_id = b.clinic_id AND d.inventory_id = b.inventory_id AND d.id > r.id
                      AND (d.batch_id IS NULL OR d.batch_id <> b.id OR (d.quantity_change >= 0 AND NOT EXISTS (
                          SELECT 1 FROM $moves original
                          WHERE d.reference_type = 'stock_correction' AND d.movement_type = 'manual_adjust_in'
                            AND original.id = d.reference_id AND original.clinic_id = d.clinic_id
                            AND original.inventory_id = d.inventory_id AND original.batch_id = d.batch_id
                            AND original.id > r.id AND original.id < d.id AND original.quantity_change < 0
                            AND d.quantity_change BETWEEN 1 AND -original.quantity_change
                      )))
                )
             WHERE m.clinic_id = ? AND m.inventory_id = ?
             ORDER BY m.id DESC LIMIT 1 FOR UPDATE NOWAIT",
            [$before, $clinicId, $inventoryId]
        );
        if (!$query) {
            throw new \RuntimeException('Inventory batch lock failed.');
        }
        $row = $query->getRowArray();
        return isset($row['receipt_id']) ? InventoryStockService::integer($row['batch_id']) : null;
    }

    private function requireTransaction(): void
    {
        $this->requireConnection($this->db);
        if ((int) $this->db->transDepth !== 1 || !$this->db->transStatus()) {
            throw new \RuntimeException('Invalid inventory movement transaction.');
        }
    }

    private function requireUsage(int $clinicId, int $usageId, int $itemId, int $quantity): array
    {
        $usage = $this->db->table('inventory_usage')->select('items_used')
            ->where(['clinic_id' => $clinicId, 'id' => $usageId])->get()->getRowArray();
        $lines = json_decode($usage['items_used'] ?? '', true);
        if (is_array($lines) && array_is_list($lines)) {
            foreach ($lines as $line) {
                if (($line['item_id'] ?? null) === $itemId && ($line['quantity_used'] ?? null) === $quantity) {
                    return $line;
                }
            }
        }
        throw new \DomainException('Inventory movement does not match usage.');
    }
}
