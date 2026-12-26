<?php include APPPATH.'Views/layouts/partials/view_permissions.php';
$item=is_array($item??null)?$item:[];$editing=!empty($editing);
$prefLink=is_array($preferred_supplier_link??null)?$preferred_supplier_link:[];
$errors=is_array(session('errors'))?session('errors'):[];
$mappingDefaults=['supplier_sku'=>$prefLink['supplier_sku']??'','pack_size_label'=>$prefLink['pack_size_label']??'','preferred_order_qty'=>$prefLink['preferred_order_qty']??'','supplier_last_unit_price'=>$prefLink['last_unit_price']??'','supplier_price_currency'=>$prefLink['currency']??'ILS'];
$value = static function (string $name, $default = '') use ($item, $mappingDefaults, $prefLink, $editing): string {
    if ($editing && $prefLink && array_key_exists($name, $mappingDefaults)) {
        // A rejected draft cannot silently rebase old terms on a newer preference or changed field.
        $priceField = in_array($name, ['supplier_last_unit_price','supplier_price_currency'], true);
        if (($priceField && (old('original_supplier_last_unit_price', null, false) !== (string) $mappingDefaults['supplier_last_unit_price']
                || old('original_supplier_price_currency', null, false) !== (string) $mappingDefaults['supplier_price_currency']))
            || old('purchasing_link_id', null, false) !== (string) $prefLink['id']
            || old('original_'.$name, null, false) !== (string) $mappingDefaults[$name]) {
            return (string) $mappingDefaults[$name];
        }
    }
    $value = old($name, $item[$name] ?? $default, false);
    return is_scalar($value) ? (string) $value : '';
};
$field=static function(string $name,string $label,string $type='text',string $attributes='', $default='')use($value,$errors):void{ ?>
    <div class="form-field"><label for="<?= esc($name,'attr') ?>"><?= esc(lang('Inventory.'.$label)) ?></label><input id="<?= esc($name,'attr') ?>" name="<?= esc($name,'attr') ?>" type="<?= esc($type,'attr') ?>" value="<?= esc($value($name,$default),'attr') ?>" <?= $attributes ?> aria-invalid="<?= isset($errors[$name])?'true':'false' ?>" <?= isset($errors[$name])?'aria-describedby="'.$name.'-error"':'' ?>><?php if(isset($errors[$name])): ?><p class="field-error" id="<?= esc($name,'attr') ?>-error"><?= esc($errors[$name]) ?></p><?php endif; ?></div>
<?php };
$categories=$editing?($categories??[]):['medication'=>lang('Inventory.categoryMedication'),'equipment'=>lang('Inventory.categoryEquipment'),'supplies'=>lang('Inventory.categorySupplies'),'consumables'=>lang('Inventory.categoryConsumables'),'other'=>lang('Inventory.categoryOther')];
?>
<section class="form-section"><header><h2><?= esc(lang('Studio.itemIdentity')) ?></h2></header><div class="item-identity-grid">
    <?php $field('item_name','itemNameRequired','text','required'); ?>
    <div class="form-field"><label for="category"><?= esc(lang('Inventory.categoryRequired')) ?></label><select id="category" name="category" required><option value=""><?= esc(lang('Inventory.selectCategory')) ?></option><?php foreach($categories as $key=>$label): ?><option value="<?= esc($key,'attr') ?>" <?= $value('category')===(string)$key?'selected':'' ?>><?= esc($label) ?></option><?php endforeach; ?></select></div>
    <?php if($editing): ?><div class="form-field"><label for="status"><?= esc(lang('Inventory.statusRequired')) ?></label><select id="status" name="status" required><?php foreach(['active'=>'statusActive','inactive'=>'statusInactive','discontinued'=>'statusDiscontinued'] as $key=>$label): ?><option value="<?= $key ?>" <?= $value('status')===$key?'selected':'' ?>><?= esc(lang('Inventory.'.$label)) ?></option><?php endforeach; ?></select></div><?php endif; ?>
</div><div class="form-field item-description"><label for="description"><?= esc(lang('Inventory.description')) ?></label><textarea id="description" name="description" rows="2"><?= esc($value('description')) ?></textarea></div></section>
<section class="form-section"><header><h2><?= esc(lang('Studio.stockAndPrice')) ?></h2></header><div class="item-stock-grid">
    <?php if($editing): ?><input type="hidden" name="expected_quantity" value="<?= esc($value('expected_quantity',$item['quantity']??''),'attr') ?>"><?php endif; ?>
    <?php $field('quantity','quantityRequired','number', $editing && $item['quantity'] < 0 ? 'readonly' : 'min="0" step="1" required');$field('min_quantity','minimumQuantityRequired','number','min="0" step="1" required'); ?>
    <div class="form-field"><label for="unit"><?= esc(lang('Inventory.unit')) ?></label><select id="unit" name="unit"><?php foreach(['pieces','boxes','bottles','tubes','packs','sets'] as $unit): ?><option value="<?= $unit ?>" <?= $value('unit','pieces')===$unit?'selected':'' ?>><?= esc(lang('Inventory.unit'.ucfirst($unit))) ?></option><?php endforeach; ?></select></div>
    <?php $field('unit_price','unitPriceRequired','number','min="0" step="0.01" required'); ?>
</div></section>
<?php $canAddSupplier = $v4Can('inventory', 'edit'); ?>
<section class="form-section"><header class="item-supplier-heading"><h2><?= esc(lang('Inventory.supplier')) ?></h2><div><a class="button secondary" href="<?= base_url('providers') ?>" target="_blank" rel="noopener"><?= esc(lang('Inventory.manageSuppliers')) ?></a><?php if($canAddSupplier): ?><button class="button secondary" type="button" data-dialog="item-supplier-dialog" hidden><?= esc(lang('Inventory.quickAdd')) ?></button><?php endif; ?></div></header><div class="form-grid">
    <div class="form-field">
        <label for="supplier_id"><?= esc(lang('Inventory.supplierDirectory')) ?></label>
        <?php $supplierId = $value('supplier_id'); $inDirectory = false; ?>
        <select id="supplier_id" name="supplier_id" data-studio-local-picker
                data-placeholder="<?= esc(lang('Inventory.noLinkedSupplier'), 'attr') ?>"
                data-clear-label="<?= esc(lang('Studio.clear'), 'attr') ?>"
                data-search-empty="<?= esc(lang('Studio.searchEmpty'), 'attr') ?>">
            <option value=""><?= esc(lang('Inventory.noLinkedSupplier')) ?></option>
            <?php foreach ($supplier_directory ?? [] as $supplier):
                $selected = $supplierId === (string) $supplier['id'];
                $inDirectory = $inDirectory || $selected;
            ?>
                <option value="<?= (int) $supplier['id'] ?>" <?= $selected ? 'selected' : '' ?>><?= esc($supplier['name']) ?></option>
            <?php endforeach ?>
            <?php // Keep an existing link absent from the active directory. Never recreate an option from submitted text.
            if ($editing && !$inDirectory && $supplierId === (string) ($item['supplier_id'] ?? '') && preg_match('/^[1-9][0-9]*$/D', $supplierId)):
                $recordedName = trim((string) ($item['supplier'] ?? ''));
            ?>
                <option value="<?= esc($supplierId, 'attr') ?>" selected hidden data-picker-retired><?= esc($recordedName !== '' ? $recordedName : lang('Inventory.reorderSupplierUnavailable')) ?></option>
            <?php endif ?>
        </select>
        <?php if ($canAddSupplier): ?>
            <p id="item-supplier-success" class="item-supplier-feedback" role="status" hidden
               data-duplicate="<?= esc(lang('Inventory.supplierAlreadyExistedSelected'), 'attr') ?>"></p>
        <?php endif ?>
    </div>
    <?php $field('supplier','customSupplierNameOptional'); ?>
</div>
<?php
$recorded = (int) ($item['supplier_id'] ?? 0);
$boundTerms = $editing && $recorded > 0 && $inDirectory && (int) $supplierId === $recorded
    && (int) ($prefLink['matched_supplier_id'] ?? 0) === $recorded
    && in_array($prefLink['currency'] ?? null, $currencies ?? [], true);
?>
<?php if ($editing && empty($allow_initial_terms)): ?>
    <p><?= esc(lang('Inventory.reorderTermsHelp')) ?>
        <a href="<?= esc(base_url('inventory/'.(int) $item['id'].'#suppliers'), 'attr') ?>"><?= esc(lang('Inventory.supplierMappings')) ?></a>
    </p>
<?php endif ?>
<?php if (!$editing || !empty($allow_initial_terms) || $boundTerms): ?>
<fieldset class="item-mapping" <?php if ($boundTerms): ?>id="reorder-terms" data-supplier="<?= $recorded ?>"<?php endif ?>>
<legend class="section-heading"><?= esc(lang('Studio.supplierTerms')) ?><?php if ($boundTerms): ?> · <bdi><?= esc($prefLink['supplier_name']) ?></bdi><?php endif ?></legend>
<?php if ($boundTerms): ?>
    <input type="hidden" name="purchasing_link_id" value="<?= (int) $prefLink['id'] ?>">
    <?php foreach ($mappingDefaults as $key => $original): ?>
        <input type="hidden" name="original_<?= $key ?>" value="<?= esc((string) $original, 'attr') ?>">
    <?php endforeach ?>
<?php endif ?>
<div class="item-mapping-grid">
<?php foreach(['supplier_sku'=>'supplierSku','pack_size_label'=>'packSize','preferred_order_qty'=>'preferredReorderQty','supplier_last_unit_price'=>'lastSupplierPrice'] as $name=>$label):$numeric=in_array($name,['preferred_order_qty','supplier_last_unit_price'],true);$field($name,$label,$numeric?'number':'text',$name==='preferred_order_qty'?'min="1" step="1"':($name==='supplier_last_unit_price'?'min="0" step="0.01"':''),$mappingDefaults[$name]);endforeach; ?>
<div class="form-field"><label for="supplier_price_currency"><?= esc(lang('Finance.currency')) ?></label><select id="supplier_price_currency" name="supplier_price_currency"><?php foreach($currencies??['ILS'] as $currency): ?><option value="<?= esc($currency,'attr') ?>" <?= $value('supplier_price_currency',$mappingDefaults['supplier_price_currency'])===$currency?'selected':'' ?>><?= esc($currency) ?></option><?php endforeach; ?></select></div>
</div></fieldset>
<?php endif ?>
</section>
<section class="form-section"><header><h2><?= esc(lang('Inventory.additionalInformation')) ?></h2></header><div class="item-dates-grid">
<?php foreach(['purchase_date'=>'purchaseDate','expiry_date'=>'expiryDate'] as $name=>$label):$date=$value($name,$name==='purchase_date'&&!$editing?date('Y-m-d'):'');$iso=$date;if($date!==''&&!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)){$parsed=\DateTimeImmutable::createFromFormat('!'.settings()->get('date_format','d/m/Y'),$date);$checks=\DateTimeImmutable::getLastErrors();$iso=$parsed&&(!$checks||(!$checks['warning_count']&&!$checks['error_count']))?$parsed->format('Y-m-d'):'';} ?>
<div class="form-field"><label for="<?= $name ?>"><?= esc(lang('Inventory.'.$label)) ?></label><input id="<?= $name ?>" name="<?= $name ?>" type="date" data-clinic-date="1" value="<?= esc($iso,'attr') ?>"><?php if($date!==''&&$iso===''): ?><p class="field-error"><?= esc(lang('Studio.previousEntry',['value'=>$date])) ?></p><?php endif; ?></div>
<?php endforeach;$field('location','storageLocation'); ?>
</div><div class="form-field item-description"><label for="notes"><?= esc(lang('Inventory.notes')) ?></label><textarea id="notes" name="notes" rows="3"><?= esc($value('notes')) ?></textarea></div></section>
<script src="<?= base_url('assets/js/studio-patient-picker.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-picker.js')) ?>" defer></script>
