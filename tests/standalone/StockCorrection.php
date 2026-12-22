<?php

declare(strict_types=1);

use App\Services\InventoryCorrection;

require dirname(__DIR__, 2).'/app/Services/InventoryCorrection.php';

$item = ['id'=>4, 'clinic_id'=>8, 'quantity'=>9];
$source = ['id'=>31, 'clinic_id'=>8, 'inventory_id'=>4, 'movement_type'=>'receive_stock',
    'quantity_before'=>3, 'quantity_change'=>6, 'quantity_after'=>9, 'batch_id'=>22,
    'reference_type'=>'inventory_receive', 'reference_id'=>4, 'unit_cost'=>'2.25'];
$batch = ['id'=>22, 'source_movement_id'=>31, 'recorded_qty'=>9, 'received_qty'=>6,
    'remaining_qty'=>4, 'balance_qty'=>4];
$usage = ['movement_type'=>'usage_consume', 'reference_type'=>'inventory_usage', 'reference_id'=>75,
    'id'=>33, 'quantity_before'=>12, 'quantity_change'=>-3] + $source;
$check = static function (int $expected, array $movement, int $used, ?array $lots) use ($item): void {
    $actual = InventoryCorrection::limit($item, $movement, $used, $lots);
    if ($actual !== $expected) throw new RuntimeException("Expected $expected, got $actual");
};
$check(4, $source, 0, [$batch]);
$check(1, $source, 5, [$batch]);
$check(0, $source, 6, [$batch]);
$check(2, $usage, 0, [$batch]);
$empty = ['balance_qty'=>0, 'remaining_qty'=>0] + $batch;
$check(0, $usage, 0, [$empty]);
$check(3, $usage, 0, [['verified_depletion'=>1] + $empty]);
$check(0, $source, 0, [['verified_depletion'=>1] + $empty]);
$check(0, ['unit_cost'=>null] + $usage, 0, [['verified_depletion'=>1] + $empty]);
$check(1, $usage, 2, [$batch]);
$check(0, $usage, 3, [$batch]);
$check(3, ['batch_id'=>null] + $usage, 0, []);
$check(0, ['batch_id'=>null] + $usage, 0, [$batch]);
$check(0, $source, 0, null);
$check(0, $source, 0, []);
foreach (['inventory_id'=>8, 'clinic_id'=>4, 'quantity_after'=>2, 'reference_id'=>12,
    'reference_type'=>'stock_correction', 'unit_cost'=>null, 'batch_id'=>99] as $key=>$bad) {
    $check(0, [$key=>$bad] + $source, 0, [$batch]);
}
foreach (['balance_qty'=>null, 'remaining_qty'=>5, 'recorded_qty'=>8, 'source_movement_id'=>77] as $key=>$bad) {
    $check(0, $source, 0, [[$key=>$bad] + $batch]);
}
if (InventoryCorrection::choices($usage) !== ['unused']) throw new RuntimeException('Usage reason mismatch');
echo "Stock correction bounds passed\n";
