<?php

declare(strict_types=1);

use App\Services\InventoryCorrection;

require dirname(__DIR__, 2).'/app/Services/InventoryMovementService.php';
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
if (InventoryCorrection::REPLACEMENT_REASONS !== ['wrongLot', 'expiry', 'cost', 'unit']) {
    throw new RuntimeException('Replacement reason list mismatch');
}
foreach (['wrongLot'=>'guideWrongLot', 'expiry'=>'guideExpiry', 'cost'=>'guideCost', 'unit'=>'guideUnit'] as $code=>$expectedKey) {
    if (!InventoryCorrection::requiresReentry($code)) throw new RuntimeException("$code should require re-entry");
    if (InventoryCorrection::guidanceKey($code) !== $expectedKey) throw new RuntimeException("$code guidance key mismatch");
}
foreach (['quantity', 'return', 'waste', 'unused', '', null, 'other'] as $code) {
    if (InventoryCorrection::requiresReentry($code)) throw new RuntimeException(($code ?? 'null').' should not require re-entry');
    if (InventoryCorrection::guidanceKey($code) !== null) throw new RuntimeException(($code ?? 'null').' should not have replacement guidance');
}
if (InventoryCorrection::unchangedScope($source) !== ['unchangedCost', 'unchangedBills', 'unchangedBatch', 'unchangedUnit']) {
    throw new RuntimeException('Receive batch unchanged scope mismatch');
}
if (InventoryCorrection::unchangedScope(['batch_id'=>null] + $source) !== ['unchangedCost', 'unchangedBills', 'unchangedUnit']) {
    throw new RuntimeException('Receive non-batch unchanged scope mismatch');
}
if (InventoryCorrection::unchangedScope($usage) !== ['unchangedCost', 'unchangedBills', 'unchangedBatch', 'unchangedUsage']) {
    throw new RuntimeException('Usage unchanged scope mismatch');
}
if (InventoryCorrection::dependencyType($source) !== 'receipt'
    || InventoryCorrection::dependencyType($usage) !== 'usage'
    || InventoryCorrection::dependencyType(['reference_type'=>'stock_correction', 'reference_id'=>31] + $source) !== 'original'
    || InventoryCorrection::dependencyType(['movement_type'=>'initial_stock', 'reference_type'=>'inventory_item'] + $source) !== null) {
    throw new RuntimeException('Dependency type mismatch');
}
$checkBlocked = static function (string $expected, array $movement, int $used, ?array $lots, string $fallback = 'blocked', array $overrideItem = []) use ($item): void {
    $actual = InventoryCorrection::blockedReason($overrideItem + $item, $movement, $used, $lots, $fallback);
    if ($actual !== $expected) throw new RuntimeException("Blocked expected $expected, got $actual");
};
$checkBlocked('correctionEntry', ['reference_type'=>'stock_correction', 'reference_id'=>31] + $source, 0, [$batch]);
$checkBlocked('unknownCost', ['unit_cost'=>null] + $source, 0, [$batch]);
$checkBlocked('unknownCost', ['unit_cost'=>null] + $source, 0, null, 'unassigned');
$checkBlocked('unassigned', ['batch_id'=>null] + $source, 0, null, 'unassigned');
$depleted = ['recorded_qty'=>0, 'verified_depletion'=>1] + $empty;
$unverifiedDepleted = ['recorded_qty'=>0, 'verified_depletion'=>0] + $empty;
$missingDepletionFlag = ['recorded_qty'=>0] + $empty;
$checkBlocked('fullyCorrected', $source, 6, [$depleted], 'blocked', ['quantity'=>0]);
$checkBlocked('depletedBatch', $source, 0, [$depleted], 'blocked', ['quantity'=>0]);
$checkBlocked('depletedBatch', $source, 2, [$depleted], 'blocked', ['quantity'=>0]);
$checkBlocked('blocked', $source, 0, [$unverifiedDepleted], 'blocked', ['quantity'=>0]);
$checkBlocked('blocked', $source, 0, [$missingDepletionFlag], 'blocked', ['quantity'=>0]);
$checkBlocked('blocked', $source, 0, [$empty], 'blocked', ['quantity'=>0]);
$checkBlocked('blocked', $source, 0, [['balance_qty'=>null] + $depleted], 'blocked', ['quantity'=>0]);
$checkBlocked('blocked', $usage, 0, [$depleted], 'blocked', ['quantity'=>0]);
$checkBlocked('fullyCorrected', $source, 6, [$unverifiedDepleted], 'blocked', ['quantity'=>0]);
$validReview = ['source'=>$source, 'limit'=>4, 'blocked'=>'blocked'];
if (InventoryCorrection::invalidInputKey($validReview, 2, 'expiry', 'Wrong date') !== null) {
    throw new RuntimeException('Valid input rejected');
}
if (InventoryCorrection::invalidInputKey($validReview, 2, 'unused', '') !== 'invalidReason') {
    throw new RuntimeException('Invalid reason not detected');
}
if (InventoryCorrection::invalidInputKey($validReview, 2, 'cost', str_repeat('a', 181)) !== 'invalidNote') {
    throw new RuntimeException('Overlong note not detected');
}
if (InventoryCorrection::invalidInputKey($validReview, 2, 'cost', null) !== 'invalidNote') {
    throw new RuntimeException('Null note not detected');
}
if (InventoryCorrection::invalidInputKey($validReview, 5, 'cost', '') !== 'invalidQuantity') {
    throw new RuntimeException('Excess quantity not detected');
}
if (InventoryCorrection::invalidInputKey(['limit'=>0, 'blocked'=>'depletedBatch', 'source'=>$source], 1, 'cost', '') !== 'depletedBatch') {
    throw new RuntimeException('Blocked review precedence mismatch');
}
echo "Stock correction bounds passed\n";
