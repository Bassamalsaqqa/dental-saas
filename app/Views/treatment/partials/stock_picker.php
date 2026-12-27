<div class="form-field"><label for="usage-item-<?= $index ?>"><?= esc($tr('select_item')) ?></label><select id="usage-item-<?= $index ?>" name="usage_items[<?= $index ?>][item_id]" class="item-select" data-treatment-stock
    data-url="<?= esc(base_url('treatment/'.($editing ? (int)$record['id'].'/edit' : 'create').'?lookup=stock'), 'attr') ?>"
    data-placeholder="<?= esc($tr('select_item'), 'attr') ?>"
    data-clear-label="<?= esc(lang('Studio.clear'), 'attr') ?>"
    data-search-loading="<?= esc(lang('Studio.loadingList'), 'attr') ?>"
    data-search-empty="<?= esc(lang('Studio.listSummaryEmpty'), 'attr') ?>">
    <option value=""><?= esc($tr('select_item')) ?></option>
    <?php $item = $inventory_items[(string)($usage['item_id'] ?? '')] ?? null; if ($item): ?>
        <option selected data-warning="<?= esc($item['warning'] ?? '', 'attr') ?>" value="<?= (int)$item['id'] ?>"
            <?php if ($showStock): ?>data-quantity="<?= (int)$item['quantity'] ?>" data-price="<?= esc($item['unit_price'],'attr') ?>"<?php endif ?>><?= esc($item['item_name'].' · '.($showStock ? $item['quantity'].' ' : '').$item['unit']) ?></option>
    <?php endif ?>
</select>
<p class="records-note" role="status" data-stock-warning><?= esc($item['warning'] ?? '') ?></p>
<?php if (!$item && !empty($usage['item_id'])): ?>
    <p class="records-note" id="usage-unavailable-<?= $index ?>" data-stock-unavailable><?= esc($tr('stock_unavailable')) ?></p>
<?php endif ?>
</div>
