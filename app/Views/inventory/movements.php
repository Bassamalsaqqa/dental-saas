<?php helper('asset');include APPPATH.'Views/layouts/partials/view_permissions.php';include APPPATH.'Views/layouts/partials/studio_icons.php';$tr=static fn(string $key,array $params=[])=>lang('Inventory.'.$key,$params); ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-directory.css') ?>?v=<?= esc(asset_version('assets/css/studio-directory.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-records.css') ?>?v=<?= esc(asset_version('assets/css/studio-records.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<header class="page-title-row registration-heading"><h1><?= esc($tr('movements')) ?></h1><nav class="records-actions"><a class="button secondary" href="<?= base_url('inventory') ?>"><?= esc($tr('backToInventory')) ?></a></nav></header>
<?php if(session('error')): ?><p class="form-notice form-notice--error" role="alert"><?= esc(session('error')) ?></p><?php endif; ?>
<section class="form-section"><form method="get" action="<?= base_url('inventory/movements') ?>" class="records-filter-grid">
<div class="form-field records-wide"><label for="movement-q"><?= esc(lang('Studio.searchDirectory')) ?></label><input id="movement-q" name="q" value="<?= esc($filters['q']??'','attr') ?>"></div>
<div class="form-field"><label for="movement-type"><?= esc($tr('status')) ?></label><select name="movement_type" id="movement-type"><?php foreach($movement_types??[] as $value=>$label): ?><option value="<?= esc($value,'attr') ?>" <?= ($filters['movement_type']??'')===$value?'selected':'' ?>><?= esc(lang('Studio.movement_'.($value?:'all'))) ?></option><?php endforeach; ?></select></div>
<div class="form-field">
    <label for="movement-item"><?= esc($tr('item')) ?></label>
    <select name="inventory_id" id="movement-item" data-studio-remote-picker
        data-url="<?= esc(site_url('inventory/movements?lookup=items'), 'attr') ?>"
        data-placeholder="<?= esc($tr('allItems'), 'attr') ?>"
        data-clear-label="<?= esc(lang('Studio.clear'), 'attr') ?>"
        data-search-loading="<?= esc(lang('Studio.loadingList'), 'attr') ?>"
        data-search-empty="<?= esc(lang('Studio.listSummaryEmpty'), 'attr') ?>">
        <option value=""><?= esc($tr('allItems')) ?></option>
        <?php if ($filters['inventory_id'] > 0): ?>
            <option selected value="<?= (int) $filters['inventory_id'] ?>"><?= esc(($selected_item['item_name'] ?? '—').' · #'.$filters['inventory_id']) ?></option>
        <?php endif ?>
    </select>
</div>
<?php foreach(['date_from'=>'dateFrom','date_to'=>'dateTo'] as $key=>$label): ?><div class="form-field"><label for="movement-<?= $key ?>"><?= esc(lang('Studio.'.$label)) ?></label><input type="date" id="movement-<?= $key ?>" name="<?= $key ?>" value="<?= esc($filters[$key]??'','attr') ?>"></div><?php endforeach; ?>
<div class="form-field">
    <label for="records-size"><?= esc(lang('Studio.pageSize')) ?></label>
    <select name="limit" id="records-size">
        <?php foreach (array_unique([10,25,50,100,$ledger['limit']]) as $size): ?>
            <option value="<?= $size ?>" <?= $size === $ledger['limit'] ? 'selected' : '' ?>><?= $size ?></option>
        <?php endforeach ?>
    </select>
</div><div class="records-actions"><button class="button primary" type="submit"><?= esc($tr('filter')) ?></button><a class="button secondary" href="<?= base_url('inventory/movements') ?>"><?= esc($tr('clear')) ?></a></div></form></section>
<section class="form-section records-surface"><div class="records-controls"><button class="button secondary" type="button" data-records-print><?= esc(lang('Studio.printPdf')) ?></button></div><p class="directory-error" data-records-error hidden role="alert"></p>
<div class="records-table-scroll"><table data-grid-widths="16,20,12,10,10,10,12" class="studio-grid directory-table records-nav-table"><thead><tr><?php foreach(['date','item','status','change','beforeAfter','cost','reference','actor'] as $label): ?><th scope="col"><?= esc($label==='beforeAfter'?lang('Studio.stockBeforeAfter'):(str_contains($label,'.')?lang($label):$tr($label))) ?></th><?php endforeach; ?></tr></thead><tbody><?php foreach($movements??[] as $row): ?><tr>
<td><?= esc(formatDateTime($row['created_at'])) ?><?php if(!empty($row['notes'])): ?><small><?= esc($row['notes']) ?></small><?php endif; ?></td><td><a data-record-link href="<?= base_url('inventory/'.(int)$row['inventory_id']) ?>"><?= esc($row['item_name']??'—') ?></a><small><?= esc(!empty($row['category'])?$tr('category'.ucfirst($row['category'])):'—') ?></small><?php if(!empty($row['batch_lot_number'])): ?><small><?= esc($tr('lot')) ?>: <?= esc($row['batch_lot_number']) ?></small><?php endif; ?><?php if(!empty($row['batch_expiry_date'])): ?><small><?= esc($tr('expiry')) ?>: <?= esc(formatDate($row['batch_expiry_date'])) ?></small><?php endif; ?></td><td><?= esc(lang('Studio.movement_'.($row['movement_type']??'unknown'))) ?></td><td><?= (int)$row['quantity_change']>0?'+':'' ?><?= (int)$row['quantity_change'] ?></td><td><span class="stock-history-pair"><span><?= esc(lang('Studio.quantityBefore')) ?> <?= (int)$row['quantity_before'] ?></span><span><?= esc(lang('Studio.quantityAfter')) ?> <?= (int)$row['quantity_after'] ?></span></span></td><td><?= isset($row['unit_cost'])?esc(formatCurrency($row['unit_cost'])):'—' ?><?php if(isset($row['total_cost'])): ?><small><?= esc($tr('totalCost')) ?> <?= esc(formatCurrency($row['total_cost'])) ?></small><?php endif; ?></td><td><?= esc(trim(ucwords(str_replace('_',' ',(string)($row['reference_type']??''))).' #'.($row['reference_id']??''))) ?></td><td><?= esc(trim(($row['actor_first_name']??'').' '.($row['actor_last_name']??''))) ?></td></tr><?php endforeach; ?></tbody></table></div>
<footer class="directory-table-footer">
    <p><?= esc($ledger['total'] ? strtr(lang('Studio.listSummary'), [
        '_START_' => ($ledger['page'] - 1) * $ledger['limit'] + 1,
        '_END_' => min($ledger['total'], $ledger['page'] * $ledger['limit']),
        '_TOTAL_' => $ledger['total'],
    ]) : lang('Studio.listSummaryEmpty')) ?></p>
    <div class="records-actions">
    <?php foreach ([-1=>'previous', 1=>'next'] as $step=>$label):
        $page = $ledger['page'] + $step;
        if ($page < 1 || $page > $ledger['pages']) continue; ?>
        <a class="button secondary" rel="<?= $step < 0 ? 'prev' : 'next' ?>"
           href="<?= esc(site_url('inventory/movements').'?'.http_build_query($filters + ['page'=>$page]), 'attr') ?>"><?= esc(lang('Studio.'.$label)) ?></a>
    <?php endforeach ?>
    </div>
</footer></section>
<script id="records-config" type="application/json"><?= json_encode(['selected'=>lang('Studio.selectedCount'),'empty'=>lang('Studio.emptyList'),'summary'=>lang('Studio.listSummary'),'summaryEmpty'=>lang('Studio.listSummaryEmpty'),'filtered'=>lang('Studio.listFiltered'),'next'=>lang('Studio.next'),'previous'=>lang('Studio.previous'),'failed'=>lang('Studio.listFailed')],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-patient-picker.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-picker.js')) ?>" defer></script><script src="<?= base_url('assets/js/studio-records.js') ?>?v=<?= esc(asset_version('assets/js/studio-records.js')) ?>" defer></script><?= $this->endSection() ?>
