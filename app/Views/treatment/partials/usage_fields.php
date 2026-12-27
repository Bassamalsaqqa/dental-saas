<?php
$showStock = has_permission('inventory', 'view');
if (!empty($atCompletion)) {
    $editing = true;
    $usageEnabled = false;
    $tr = static fn(string $key) => lang('Treatment.'.$key);
}
?>
<section class="form-section">
    <header class="clinical-details-heading">
        <?php if (empty($atCompletion)): ?><h2><?= esc($tr('inventory_usage')) ?></h2><?php endif ?>
        <label class="clinical-switch">
            <input type="checkbox" name="usage_enabled" id="usageEnabled" value="1" <?= $usageEnabled?'checked':'' ?>>
            <span><?= esc(empty($atCompletion) ? lang('Examination.enable') : $tr($additional ? 'additionalMaterials' : 'recordMaterials')) ?></span>
        </label>
    </header>
<div id="usageSection" <?= $usageEnabled?'':'hidden' ?>><?php if (empty($atCompletion)): ?><div class="form-field treatment-usage-date"><label for="usage_date"><?= esc($tr('usage_date_required')) ?></label><input type="date" name="usage_date" id="usage_date" value="<?= esc($input('usage_date',date('Y-m-d')),'attr') ?>"></div><?php endif ?>
<div id="usageItemsContainer"><?php foreach(array_values($usageRows) as $index=>$usage): ?><div class="usage-item treatment-usage-row">
<?php include APPPATH.'Views/treatment/partials/stock_picker.php'; ?>
<div class="form-field"><label for="usage-quantity-<?= $index ?>"><?= esc($tr('quantity_required')) ?></label><input id="usage-quantity-<?= $index ?>" type="number" inputmode="numeric" min="1" name="usage_items[<?= $index ?>][quantity]" value="<?= esc($usage['quantity']??'','attr') ?>" class="quantity-input"></div>
<?php if (empty($atCompletion) && $showStock): ?>
<div class="form-field"><label for="usage-unit-<?= $index ?>"><?= esc($tr('unit_cost')) ?></label><input id="usage-unit-<?= $index ?>" class="unit-cost" readonly></div><div class="form-field"><label for="usage-total-<?= $index ?>"><?= esc($tr('total_cost')) ?></label><input id="usage-total-<?= $index ?>" class="total-cost" readonly></div>
<?php endif ?>
<button type="button" class="button destructive" data-remove-usage><?= esc($tr('remove')) ?></button></div><?php endforeach; ?></div>
<div class="treatment-usage-footer"><button type="button" class="button secondary" id="addUsageItem"><?= esc($tr('add_item')) ?></button>
<?php if (empty($atCompletion) && $showStock): ?>
<div><span><?= esc($tr('total_cost')) ?></span><strong id="usageGrandTotal"></strong></div>
<?php endif ?>
</div>
<p class="form-notice" role="status" data-material-shortage hidden><?= esc($tr('materialShortage')) ?></p>
<?php if (!empty($atCompletion)): ?>
    <?php if ($presetRevision !== null): ?>
        <input type="hidden" name="materials_revision" value="<?= esc($presetRevision, 'attr') ?>">
        <label class="clinical-switch"><input type="checkbox" name="remember_materials" value="1">
            <span><?= esc($tr('rememberMaterials')) ?></span>
        </label>
    <?php endif ?>
<?php else: ?>
<div class="form-field"><label for="usage_notes"><?= esc($tr('optional_usage_notes_placeholder')) ?></label><textarea name="usage_notes" id="usage_notes" rows="3"><?= esc($input('usage_notes')) ?></textarea></div>
<?php endif ?>
</div></section>
<script type="application/json" id="treatment-form-config"><?= json_encode(['symbol'=>settings()->getCurrencySymbol(),'position'=>settings()->get('currency_position','before')],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
