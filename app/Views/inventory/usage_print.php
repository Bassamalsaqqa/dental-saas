<?php
$unit = $usage['cost_currency'] ?? lang('Finance.providerCurrencyUnknown');
$warning = false;
$number = static function ($value) use (&$warning) {
    if (is_numeric($value) && is_finite((float) $value)) return $value;
    if ($value !== null) $warning = true;
    return null;
};
$cost = static fn($value) => $number($value) !== null
    ? number_format((float) $value, 2) . ' ' . $unit : '—';
$sections = [
    [lang('Inventory.usageHistory'), [
        'Inventory.date' => formatDate($usage['usage_date']),
        'Inventory.created' => formatDateTime($usage['created_at']),
        'Inventory.recordedBy' => trim($usage['recorded_by_name'] . ' ' . $usage['recorder_last_name']),
        'Inventory.treatment' => trim($usage['treatment_name'] . ' ' . $usage['treatment_reference']),
        'Inventory.patient' => trim($usage['first_name'] . ' ' . $usage['last_name']),
        'Inventory.notes' => $usage['notes'],
        'Inventory.totalMaterialCost' => $cost($usage['total_cost']),
    ]],
];
$items = json_decode((string) $usage['items_used']);
$warning = $warning || !is_array($items) || !$items;
foreach (is_array($items) ? $items : [] as $item) {
    if (!is_object($item) || !is_string($item->item_name ?? null) || trim($item->item_name) === '') {
        $warning = true;
        if (!is_object($item)) continue;
    }
    $sections[] = [is_string($item->item_name ?? null) && trim($item->item_name) !== '' ? $item->item_name : lang('Inventory.itemsUsed'), [
        'Inventory.quantity' => $number($item->quantity_used ?? $item->quantity ?? null) ?? '—',
        'Inventory.unitCost' => $cost($item->unit_cost ?? null),
        'Inventory.totalCost' => $cost($item->total_cost ?? null),
    ]];
}
if ($warning) $sections[] = [lang('Inventory.unreadableItems'), []];
echo view('layouts/clinical_print', [
    'heading' => lang('Inventory.inventoryUsage'),
    'reference' => $usage['id'],
    'clinic' => $clinic,
    'sections' => $sections,
]);
