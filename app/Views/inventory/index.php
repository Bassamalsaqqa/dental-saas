<?php
helper('asset');include APPPATH.'Views/layouts/partials/view_permissions.php';include APPPATH.'Views/layouts/partials/studio_icons.php';
$stockConfig=['url'=>base_url('inventory/getInventoryData'),'statsUrl'=>base_url('inventory/getInventoryStats'),'recordBase'=>base_url('inventory/'),'locale'=>service('request')->getLocale(),'today'=>date('Y-m-d'),'currency'=>['symbol'=>settings()->getCurrencySymbol(),'position'=>settings()->get('currency_position','before')],'can'=>['view'=>$v4Can('inventory','view'),'edit'=>$v4Can('inventory','edit'),'delete'=>$v4Can('inventory','delete')],'labels'=>[],'categories'=>[],'units'=>[]];
foreach(['requestDenied','loadingList','refreshingList','previousResults','stockManage','stockNoSupplier','stockNoExpiry','stockZero','stockListCount','stockFilteredCount','stockNothing','stockNothingHelp','stockLoadFailed','stockStatsFailed','stockRecord','stockShowRecord','stockRowActions','editRecord','delete','deleteFailed','exportFailed','recordId','category','quantity','unitPrice','supplier','expiry','status'] as $key)$stockConfig['labels'][$key]=lang('Studio.'.$key);
$stockConfig['access'] = [
    'session' => lang('Studio.commandSession'),
    'disabled' => lang('Studio.commandAccountDisabled'),
    'context' => lang('Studio.contextChanged'),
    'forbidden' => lang('Studio.commandForbidden'),
];
$stockConfig['labels']['reload'] = lang('ActivityLog.refresh');
$stockConfig['labels']['edit'] = lang('UserRole.edit');
foreach (['deleteUnconfirmed', 'expiryAlerts', 'itemExpiry', 'expiredLabel', 'itemExpiryReview', 'batchExpiry', 'batchExpired', 'batchReviewDate', 'batchReview', 'batchStockChanged', 'recordedStock'] as $key) {
    $stockConfig['labels'][$key] = lang('Inventory.'.$key);
}
foreach(['medication','equipment','supplies','consumables','other'] as $key)$stockConfig['categories'][$key]=lang('Inventory.category'.ucfirst($key));
foreach(['pieces','boxes','bottles','tubes','packs','sets'] as $key)$stockConfig['units'][$key]=lang('Inventory.unit'.ucfirst($key));
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-stock-pilot.css') ?>?v=<?= esc(asset_version('assets/css/studio-stock-pilot.css')) ?>">
<?php if($v4Can('inventory','create')): ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-create-dialog.css') ?>?v=<?= esc(asset_version('assets/css/studio-create-dialog.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-items.css') ?>?v=<?= esc(asset_version('assets/css/studio-items.css')) ?>"><?php endif ?><?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="stock-page">
<?php $canUseStock = $v4Can('inventory', 'edit'); ?>
<header class="stock-heading">
    <h1><?= esc(lang('Studio.stockWorkspace')) ?></h1>
    <div class="stock-heading-actions">
        <?php if ($canUseStock): ?>
            <a class="button primary" href="<?= base_url('inventory/usage') ?>"><?= esc(lang('Inventory.recordUsage')) ?></a>
        <?php endif ?>
        <?php if ($v4Can('inventory', 'create')): ?>
            <a class="button <?= $canUseStock ? 'secondary' : 'primary' ?>" data-native-create="inventory-create-dialog"
               href="<?= base_url('inventory/create?return_to=inventory') ?>"><?= $studioIcon('plus') ?><?= esc(lang('Studio.addInventoryItem')) ?></a>
        <?php endif ?>
        <a class="button secondary" href="<?= base_url('inventory/usage-history') ?>"><?= $studioIcon('clock') ?><?= esc(lang('Inventory.usageHistory')) ?></a>
    </div>
</header>
<?php if(empty($languageRetry) && session('error')): ?><p class="stock-error" role="alert"><?= esc(session('error')) ?></p><?php endif; ?>
<section class="stock-overview" aria-label="<?= esc(lang('Studio.stockReview'),'attr') ?>">
<div class="stock-attention"><div class="stock-attention-title"><?= $studioIcon('bell') ?><h2><?= esc(lang('Studio.stockReview')) ?></h2></div><div class="stock-attention-links"><a class="stock-alert stock-alert--amber" href="<?= base_url('inventory/low-stock') ?>"><span><strong><?= esc(lang('Inventory.activeShortages')) ?></strong><small><span><span><?= esc(lang('Inventory.lowStockItems')) ?></span><b data-stock-stat="low_stock_items">—</b></span><span><span><?= esc(lang('Inventory.includingZero')) ?></span><b data-stock-stat="out_of_stock_items">—</b></span></small></span><?= $studioIcon('box') ?></a>
<nav class="stock-alert stock-alert--rust" aria-labelledby="stock-expiry-title">
    <div>
        <strong id="stock-expiry-title"><?= esc(lang('Inventory.expiryAlerts')) ?></strong>
        <small>
            <a class="button secondary" href="<?= base_url('inventory/expired') ?>"><?= esc(lang('Inventory.expiredItems')) ?> <b data-stock-stat="expired_items">—</b></a>
            <a class="button secondary" href="<?= base_url('inventory/expired?scope=review') ?>"><?= esc(lang('Inventory.expiryReview')) ?> <b data-stock-stat="batch_review_items">—</b></a>
        </small>
    </div>
    <?= $studioIcon('clock') ?>
</nav>
</div><p id="stock-stats-error" role="status" hidden></p></div>
</section>
<section class="stock-catalogue" aria-labelledby="stock-list-title" id="stock-catalogue">
<header class="stock-catalogue-heading"><div class="stock-catalogue-identity"><h2 id="stock-list-title"><?= esc(lang('Studio.stockCatalogue')) ?></h2><dl class="workspace-counts"><div><dt><?= esc(lang('Inventory.totalItems')) ?></dt><dd data-stock-stat="total_items">—</dd></div><div><dt><?= esc(lang('Inventory.statusActive')) ?></dt><dd data-stock-stat="active_items">—</dd></div></dl></div><div class="stock-utilities"><a class="button secondary" href="<?= base_url('inventory/movements') ?>"><?= esc(lang('Inventory.movements')) ?></a><div class="stock-menu workspace-action-menu"><button type="button" class="button secondary" popovertarget="stock-tools-menu"><?= $studioIcon('menu') ?><?= esc(lang('Studio.stockOtherTools')) ?></button><nav id="stock-tools-menu" popover="auto" data-studio-menu-panel><?php foreach(['reorder-list'=>'Inventory.reorderList','templates'=>'Inventory.templateCatalog'] as $url=>$label): ?><a href="<?= base_url('inventory/'.$url) ?>"><?= esc(lang($label)) ?></a><?php endforeach; ?><button type="button" data-stock-export="csv"><?= esc(lang('Studio.stockExport')) ?> · CSV</button><button type="button" data-stock-export="print"><?= esc(lang('Studio.printPdf')) ?></button></nav></div></div></header>
<form id="stock-search-form" class="stock-toolbar" role="search"><div class="stock-search"><label for="stock-search"><?= esc(lang('Studio.stockSearch')) ?></label><div><?= $studioIcon('search') ?><input id="stock-search" name="search" type="search" autocomplete="off"></div></div><div class="stock-control"><label for="stock-sort"><?= esc(lang('Studio.sort')) ?></label><select id="stock-sort"><option value="1:asc"><?= esc(lang('Studio.nameAsc')) ?></option><option value="1:desc"><?= esc(lang('Studio.nameDesc')) ?></option><option value="3:asc"><?= esc(lang('Studio.stockSortQuantity')) ?></option><option value="6:asc"><?= esc(lang('Inventory.sortItemExpiry')) ?></option></select></div><div class="stock-control stock-size"><label for="stock-size"><?= esc(lang('Studio.pageSize')) ?></label><select id="stock-size"><?php include APPPATH . 'Views/components/page_sizes.php'; ?></select></div></form>
<div id="stock-error" class="stock-error" role="alert" hidden><p></p><button type="button" class="button secondary" id="stock-retry"><?= esc(lang('Studio.retry')) ?></button></div>
<div class="stock-table-space"><div id="stock-loading" class="stock-loading" role="status"><?= esc(lang('Studio.loadingList')) ?></div><div id="stock-empty" class="stock-empty" hidden><div><?= $studioIcon('search') ?><h3><?= esc(lang('Studio.stockNothing')) ?></h3><p><?= esc(lang('Studio.stockNothingHelp')) ?></p><button class="button secondary" type="button" id="stock-clear"><?= esc(lang('Studio.stockClearSearch')) ?></button></div></div>
<table data-stack-records class="stock-table studio-grid" data-grid-widths="24,11,12,14,18,11,10" id="stock-table" hidden><colgroup><col class="stock-col-item"><col class="stock-col-quantity"><col class="stock-col-price"><col class="stock-col-supplier"><col class="stock-col-expiry"><col class="stock-col-state"><col class="stock-col-action"></colgroup><thead><tr><?php foreach(['Inventory.item','Inventory.recordedStock','Inventory.unitPrice','Inventory.supplier','Inventory.expiryDate','Studio.stockRecordStatus','Studio.actions'] as $label): ?><th scope="col"><?= esc(lang($label)) ?></th><?php endforeach; ?></tr></thead><tbody id="stock-rows"></tbody></table></div>
<footer class="stock-footer"><p id="stock-result-count" role="status"></p><div><button type="button" class="button secondary" id="stock-prev" disabled><?= esc(lang('Studio.previous')) ?></button><span id="stock-page-number"></span><button type="button" class="button secondary" id="stock-next" disabled><?= esc(lang('Studio.next')) ?></button></div></footer></section>
<dialog id="stock-item-dialog" class="stock-item-dialog" aria-labelledby="stock-item-title"><header><div><h2 id="stock-item-title"></h2></div><button type="button" class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header><div id="stock-item-flags" class="stock-item-flags"></div><dl id="stock-item-facts"></dl><nav id="stock-item-actions"></nav></dialog>
<dialog id="stock-delete-dialog" class="stock-delete-dialog" aria-labelledby="stock-delete-title"><header><h2 id="stock-delete-title"><?= esc(lang('Studio.confirmDelete')) ?></h2><button type="button" class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header><p id="stock-delete-name"></p><p class="stock-error" id="stock-delete-error" role="alert" hidden></p><footer><button type="button" class="button secondary" id="stock-delete-cancel"><?= esc(lang('UI.cancel')) ?></button><button type="button" class="button stock-destructive" id="stock-delete-confirm"><?= esc(lang('Studio.delete')) ?></button></footer></dialog>
</div>
<script type="application/json" id="stock-config"><?= json_encode($stockConfig,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script>
<?php if($v4Can('inventory','create')): ?>
<?= view('components/studio_native_create_dialog',['studioIcon'=>$studioIcon,'tenantCreate'=>true,'createId'=>'inventory-create-dialog','createTitle'=>lang('Inventory.addNewInventoryItem'),'createAction'=>base_url('inventory/store'),'createSource'=>'inventory_quick_create','createReturn'=>$return_to ?? 'inventory','createFields'=>'inventory/partials/studio_item_fields','createData'=>array_merge($this->getData(),['editing'=>false,'item'=>[]]),'createFullPage'=>base_url('inventory/create?'.http_build_query(['return_to'=>$return_to ?? 'inventory'])),'createSubmit'=>lang('Inventory.addItem')]) ?>
<?= view('inventory/partials/studio_supplier_dialog') ?>
<script src="<?= base_url('assets/js/studio-items.js') ?>?v=<?= esc(asset_version('assets/js/studio-items.js')) ?>" defer></script>
<?php endif ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-stock-pilot.js') ?>?v=<?= esc(asset_version('assets/js/studio-stock-pilot.js')) ?>" defer></script><?= $this->endSection() ?>
