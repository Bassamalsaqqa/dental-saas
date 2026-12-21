<?php helper('asset');include APPPATH.'Views/layouts/partials/view_permissions.php';$canReorder = $v4Can('inventory', 'edit');$tr=static fn(string $key,array $params=[])=>lang('Inventory.'.$key,$params); ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-directory.css') ?>?v=<?= esc(asset_version('assets/css/studio-directory.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-records.css') ?>?v=<?= esc(asset_version('assets/css/studio-records.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<header class="page-title-row registration-heading"><h1><?= esc($tr('lowStockItems')) ?></h1><nav class="records-actions"><a class="button secondary" href="<?= base_url('inventory') ?>"><?= esc($tr('backToInventory')) ?></a><a class="button primary" href="<?= base_url('inventory/reorder-list') ?>"><?= esc($tr('reorderList')) ?></a></nav></header>
<?php if(session('error')): ?><p class="form-notice form-notice--error" role="alert"><?= esc(session('error')) ?></p><?php endif; ?>
<section class="records-note">
    <h2><?= esc($tr('activeShortages')) ?></h2>
    <p><?= esc($tr('activeShortagesHelp')) ?></p>
    <p><?= esc(lang('Studio.openReorderCount',['count'=>(int)($open_reorder_count??0)])) ?></p>
    <?php if ($canReorder): ?>
        <p><?= esc($tr('lowStockReorderHelp', ['action' => $tr('addToReorderList')])) ?></p>
    <?php endif ?>
</section>
<section class="form-section records-surface"><div class="records-controls"><div class="form-field records-search"><label for="records-search"><?= esc(lang('Studio.searchDirectory')) ?></label><input type="search" id="records-search" autocomplete="off"></div><div class="form-field"><label for="records-size"><?= esc(lang('Studio.pageSize')) ?></label><select id="records-size"><?php include APPPATH . 'Views/components/page_sizes.php'; ?></select></div><button class="button secondary" type="button" data-records-csv>CSV</button><button class="button secondary" type="button" data-records-print><?= esc(lang('Studio.printPdf')) ?></button></div><p class="directory-error" data-records-error hidden role="alert"></p><button class="button secondary" type="button" data-records-retry hidden><?= esc(lang('Studio.retry')) ?></button>
<table data-stack-records aria-label="<?= esc($tr('lowStockItems'), 'attr') ?>" data-grid-widths="20,11,9,9,11,15,12,13" class="studio-grid directory-table records-table" data-low-stock-source="<?= base_url('inventory/getLowStockData') ?>" data-record-base="<?= base_url('inventory/') ?>"><thead><tr><?php foreach(['item','category','quantity','minimum','unitPrice','supplier','itemExpiry','actions'] as $label): ?><th scope="col" <?= $label==='actions'?'data-no-export':'' ?>><?= esc($tr($label)) ?></th><?php endforeach; ?></tr></thead><tbody></tbody></table></section>
<script id="records-config" type="application/json"><?= json_encode(['money'=>['symbol'=>settings()->getCurrencySymbol(),'position'=>settings()->get('currency_position','before')],'categories'=>['medication'=>$tr('categoryMedication'),'equipment'=>$tr('categoryEquipment'),'supplies'=>$tr('categorySupplies'),'consumables'=>$tr('categoryConsumables'),'other'=>$tr('categoryOther')],'actions'=>$tr('viewDetails'),
    'reorder'=>$canReorder ? $tr('lowStockReorder') : null,
    'loading'=>lang('Studio.loadingList'),'selected'=>lang('Studio.selectedCount'),'empty'=>lang('Studio.emptyList'),'summary'=>lang('Studio.listSummary'),'summaryEmpty'=>lang('Studio.listSummaryEmpty'),'filtered'=>lang('Studio.listFiltered'),'next'=>lang('Studio.next'),'previous'=>lang('Studio.previous'),'failed'=>lang('Studio.listFailed')],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-records.js') ?>?v=<?= esc(asset_version('assets/js/studio-records.js')) ?>" defer></script><?= $this->endSection() ?>
