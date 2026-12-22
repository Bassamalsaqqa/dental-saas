<?php

namespace App\Services;

use App\Models\InventoryBatchModel;
use CodeIgniter\Database\BaseConnection;

/** Only compensate a proven movement. The original receipt, usage and booked amounts stay intact. */
final class InventoryCorrection
{
    public function __construct(private BaseConnection $db) {}

    public static function choices(array $source): array
    {
        return match ($source['movement_type'] ?? '') {
            'receive_stock' => ['quantity', 'return', 'waste', 'wrongLot', 'expiry', 'cost', 'unit'],
            'initial_stock', 'manual_adjust_in' => ['quantity', 'waste'],
            'usage_consume' => ['unused'],
            'manual_adjust_out' => ['quantity'],
            default => [],
        };
    }

    public static function limit(array $item, array $source, int $corrected, ?array $batches): int
    {
        $change = (int) ($source['quantity_change'] ?? 0);
        $itemId = (int) $item['id'];
        $reference = $source['reference_type'] ?? '';
        $valid = match ($source['movement_type'] ?? '') {
            'receive_stock' => $change > 0 && $reference === 'inventory_receive',
            'initial_stock' => $change > 0 && $reference === 'inventory_item',
            'manual_adjust_in', 'manual_adjust_out' =>
                ($change > 0) === ($source['movement_type'] === 'manual_adjust_in')
                && in_array($reference, ['inventory_adjustment', 'inventory_item'], true),
            'usage_consume' => $change < 0 && $reference === 'inventory_usage',
            default => false,
        };
        if (!$valid || $batches === null || $corrected < 0 || !is_numeric($source['unit_cost'] ?? null)
            || (float) $source['unit_cost'] < 0 || (float) $source['unit_cost'] > 99999999.99
            || min((int) $source['quantity_before'], (int) $source['quantity_after']) < 0
            || (int) $source['clinic_id'] !== (int) $item['clinic_id'] || (int) $source['inventory_id'] !== $itemId
            || (int) $source['reference_id'] < 1 || ($reference !== 'inventory_usage' && (int) $source['reference_id'] !== $itemId)
            || (int) $source['quantity_before'] + $change !== (int) $source['quantity_after']) {
            return 0;
        }
        $available = $change > 0 ? (int) $item['quantity'] : 2147483647 - (int) $item['quantity'];
        if (isset($source['batch_id'])) {
            $batch = array_column($batches, null, 'id')[$source['batch_id']] ?? null;
            if (!isset($batch['balance_qty']) || (int) $batch['balance_qty'] !== (int) $batch['remaining_qty']
                || (int) $batch['recorded_qty'] !== (int) $item['quantity']
                || ($change > 0 && (int) $batch['source_movement_id'] !== (int) $source['id'])) {
                return 0;
            }
            $remaining = (int) $batch['remaining_qty'];
            if ($remaining < 0 || ($remaining === 0 && (empty($batch['verified_depletion'])
                || (int) $batch['source_movement_id'] >= (int) $source['id']))) {
                return 0;
            }
            $available = min($available, $change > 0 ? $remaining : (int) $batch['received_qty'] - $remaining);
        } elseif ($batches) {
            // An unassigned withdrawal could make all other lot balances uncertain.
            return 0;
        }
        return max(0, min(abs($change) - $corrected, $available));
    }

    public function review(array $item, int $sourceId, bool $includeHistory = false): ?array
    {
        $scope = ['clinic_id'=>$item['clinic_id'], 'inventory_id'=>$item['id']];
        $moves = fn() => $this->db->table('inventory_stock_movements')->where($scope);
        $source = $moves()->where('id', $sourceId)->get()->getRowArray();
        if (!$source) return null;
        $batch = null;
        $blocked = 'blocked';
        if (isset($source['batch_id'])) {
            $batch = (new InventoryBatchModel($this->db))->correctionBatch(
                (int) $item['clinic_id'], (int) $item['id'], (int) $source['batch_id']
            );
            $batches = $batch ? [$batch] : null;
        } elseif ($this->db->table('inventory_batches')->where($scope)->limit(1)->get()->getRowArray()) {
            $batches = null;
            $blocked = 'unassigned';
        } else {
            $batches = [];
        }
        if (!is_numeric($source['unit_cost'] ?? null)) {
            $blocked = 'unknownCost';
        }
        $sum = $moves()->select('SUM(ABS(quantity_change)) AS corrected', false)
            ->where(['reference_type'=>'stock_correction', 'reference_id'=>$sourceId])->get()->getRowArray();
        $corrected = (int) $sum['corrected'];
        $history = $includeHistory ? $moves()->select('id, quantity_change, notes, created_at')
            ->where(['reference_type'=>'stock_correction', 'reference_id'=>$sourceId])
            ->orderBy('id', 'DESC')->limit(10)->get()->getResultArray() : [];
        return compact('source', 'batch', 'corrected', 'history', 'blocked')
            + ['limit'=>self::limit($item, $source, $corrected, $batches)];
    }
}
