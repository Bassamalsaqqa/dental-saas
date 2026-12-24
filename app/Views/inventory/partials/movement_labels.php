<?php
$movementLabel = static function (string $type): string {
    $key = 'Studio.movement_'.$type;
    $label = lang($key);
    return $label !== $key ? $label : ($type ?: lang('Studio.movement_unknown'));
};
$isStockReceipt = static fn(array $movement): bool =>
    ($movement['movement_type'] ?? '') === 'receive_stock'
    && ($movement['reference_type'] ?? '') === 'inventory_receive'
    && (int) ($movement['id'] ?? 0) > 0;
$movementReference = static function (array $movement) use ($isStockReceipt): string {
    if ($isStockReceipt($movement)) {
        return lang('Inventory.stockReceipt').' #'.(int) $movement['id'];
    }
    $reference = match ($movement['reference_type'] ?? '') {
        'inventory_item' => lang('Inventory.item'),
        'inventory_adjustment' => lang('Inventory.stockAdjustment'),
        'stock_correction' => lang('StockCorrection.linked'),
        'inventory_usage' => lang('Inventory.inventoryUsage'),
        default => $movement['reference_type'] ?? '',
    };
    return trim($reference.(!empty($movement['reference_id']) ? ' #'.$movement['reference_id'] : '')) ?: '—';
};
