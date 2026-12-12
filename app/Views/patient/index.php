<?php helper('asset'); include APPPATH.'Views/layouts/partials/view_permissions.php'; include APPPATH.'Views/layouts/partials/studio_icons.php'; ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-create-dialog.css') ?>?v=<?= esc(asset_version('assets/css/studio-create-dialog.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-directory.css') ?>?v=<?= esc(asset_version('assets/css/studio-directory.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$directoryType='patient';
$inventory=$directoryType==='inventory';
$module=$inventory?'inventory':'patients';
$directoryTitle=lang($inventory?'Inventory.inventoryManagement':'UI.patientPatientRegistry');
$directory=[
 'money'=>$inventory?['symbol'=>settings()->getCurrencySymbol(),'position'=>settings()->get('currency_position','before')]:null,'requestDenied'=>lang('Studio.requestDenied'),'previousResults'=>lang('Studio.previousResults'),'type'=>$directoryType,'url'=>base_url($inventory?'inventory/getInventoryData':'patient/get-data'),
 'statsUrl'=>base_url($inventory?'inventory/getInventoryStats':'patient/get-statistics'),
 'recordBase'=>base_url($inventory?'inventory/':'patient/'),'appBase'=>rtrim(base_url(),'/').'/',
 'title'=>$directoryTitle,'locale'=>service('request')->getLocale(),
 'can'=>['view'=>$v4Can($module,'view'),'edit'=>$v4Can($module,'edit'),'delete'=>$v4Can($module,'delete'),'book'=>$v4Can('appointments','create'),'exam'=>$v4Can('examinations','create'),'treatment'=>$v4Can('treatments','create')],
 'labels'=>[],
];
foreach(['searchHint','loadingList','listFailed','emptyList','retry','actions','close','delete','deleteFailed','cancel','confirmDelete','currentPageExport','pageSize','sort','oldest','newest','nameAsc','nameDesc','openRecord','editRecord','book','examination','treatment','chart','status','registered','phone','email','birth','gender','exams','recordId','category','quantity','unitPrice','supplier','expiry','exportFailed','previous','next','listSummary','listSummaryEmpty','listFiltered','details','unknown','statusFilterUnavailable'] as $key)$directory['labels'][$key]=lang('Studio.'.$key);
$directory['statuses']=['active'=>lang('UI.patientStatusActive'),'inactive'=>lang('UI.patientStatusInactive'),'archived'=>lang('Studio.archived'),'pending'=>lang('UI.patientStatusPending')];
$directory['categories']=[];foreach(['medication','equipment','supplies','consumables','other'] as $value)$directory['categories'][$value]=lang('Inventory.category'.ucfirst($value));
$directory['units']=[];foreach(['pieces','boxes','bottles','tubes','packs','sets'] as $value)$directory['units'][$value]=lang('Inventory.unit'.ucfirst($value));
$directory['genders']=['male'=>lang('UI.patientMale'),'female'=>lang('UI.patientFemale'),'other'=>lang('UI.patientOther')];
$directory['headings']=$inventory?[lang('Inventory.item'),lang('Inventory.category'),lang('Inventory.quantity'),lang('Inventory.unitPrice'),lang('Inventory.supplier'),lang('Inventory.expiryDate'),lang('Inventory.status'),lang('Inventory.actions')]:[lang('UI.patientName'),lang('Studio.contactDetails'),lang('UI.patientStatus'),lang('Studio.registered'),lang('Studio.actions')];
?>
<header class="page-title-row registration-heading"><h1><?= esc($directoryTitle) ?></h1><div class="directory-heading-actions">
<?php if($inventory): ?><details class="directory-tools"><summary class="button secondary"><?= esc(lang('Studio.inventoryTools')) ?></summary><nav><?php foreach(['reorder-list'=>'Inventory.reorderList','low-stock'=>'Inventory.lowStockItems','expired'=>'Inventory.expiredItems','movements'=>'Inventory.movements','usage'=>'Inventory.recordUsage','usage-history'=>'Inventory.usageHistory','templates'=>'Inventory.templateCatalog'] as $path=>$label): ?><a href="<?= base_url('inventory/'.$path) ?>"><?= esc(lang($label)) ?></a><?php endforeach; ?></nav></details><?php endif; ?>
<?php if($v4Can($module,'create')): ?><a class="button primary" <?= !$inventory?'data-patient-create-open':'' ?> href="<?= base_url($inventory?'inventory/create?return_to=inventory':'patient/create?return_to=patients') ?>"><?= $studioIcon('plus') ?><?= esc(lang($inventory?'Studio.addInventoryItem':'Studio.register')) ?></a><?php endif; ?></div></header>
<?php if(session('error')): ?><div class="directory-error" role="alert"><?= esc(session('error')) ?></div><?php endif; ?>
<section class="directory-summary" aria-label="<?= esc(lang('Studio.details'),'attr') ?>">
<?php foreach($inventory?['total_items'=>'Inventory.totalItems','active_items'=>'Inventory.statusActive','low_stock_items'=>'Inventory.lowStockItems','out_of_stock_items'=>'Inventory.outOfStock']:['total_patients'=>'UI.patientTotalPatients','active_patients'=>'UI.patientActivePatients','new_patients'=>'UI.patientNewPatients','monthly_patients'=>'UI.patientThisMonth'] as $key=>$label): ?><div><strong data-stat="<?= esc($key,'attr') ?>">&mdash;</strong><span><?= esc(lang($label)) ?></span></div><?php endforeach; ?>
</section>
<section id="directory-panel" class="directory-panel" data-initial-loading="true" aria-label="<?= esc($directoryTitle,'attr') ?>">
<div class="directory-controls"><div class="directory-search"><label for="directory-search"><?= esc(lang('Studio.searchDirectory')) ?></label><input id="directory-search" type="search" autocomplete="off" placeholder="<?= esc(lang($inventory?'Inventory.searchInventoryItems':'UI.patientSearchPlaceholder'),'attr') ?>"></div><div class="directory-control"><label for="directory-size"><?= esc(lang('Studio.pageSize')) ?></label><select id="directory-size"><?php include APPPATH . 'Views/components/page_sizes.php'; ?></select></div><div class="directory-control"><label for="directory-sort"><?= esc(lang('Studio.sort')) ?></label><select id="directory-sort"><option value="<?= $inventory?'asc':'desc' ?>"><?= esc(lang($inventory?'Studio.nameAsc':'Studio.newest')) ?></option><option value="<?= $inventory?'desc':'asc' ?>"><?= esc(lang($inventory?'Studio.nameDesc':'Studio.oldest')) ?></option></select></div><div class="directory-tools directory-export workspace-action-menu"><button type="button" class="button secondary" popovertarget="directory-export-menu"><?= esc(lang('Studio.currentPageExport')) ?></button><nav id="directory-export-menu" popover="auto" data-studio-menu-panel><button type="button" data-export="csv">CSV</button><button type="button" data-export="print"><?= esc(lang('Studio.printPdf')) ?></button></nav></div></div>
<p class="directory-error" id="directory-error" hidden role="alert"></p><button class="button secondary" id="directory-retry" hidden><?= esc(lang('Studio.retry')) ?></button><p class="directory-loading" id="directory-loading" role="status"><?= esc(lang('Studio.loadingList')) ?></p>
<div id="directory-mobile-records" class="directory-mobile-records"></div>
<table data-grid-widths="27,18,22,17,16" id="directory-table" class="studio-grid directory-table" data-type="<?= esc($directoryType,'attr') ?>"><thead><tr><?php foreach($directory['headings'] as $heading): ?><th scope="col"><?= esc($heading) ?></th><?php endforeach; ?></tr></thead><tbody></tbody></table>
<footer class="directory-table-footer">
    <span id="directory-count" role="status"></span>
    <nav aria-label="<?= esc(lang('Studio.pageSize'),'attr') ?>">
        <button type="button" class="button secondary" id="directory-prev" disabled><?= esc(lang('Studio.previous')) ?></button>
        <button type="button" class="button secondary" id="directory-next" disabled><?= esc(lang('Studio.next')) ?></button>
    </nav>
</footer>
</section>
<dialog id="directory-actions" class="directory-drawer" aria-labelledby="directory-record-title"><header><h2 id="directory-record-title"></h2><button class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header><dl id="directory-record-facts"></dl><nav id="directory-record-actions"></nav></dialog>
<dialog id="directory-delete" class="help-dialog" aria-labelledby="directory-delete-title"><header><h2 id="directory-delete-title"><?= esc(lang('Studio.confirmDelete')) ?></h2><button class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header><p id="directory-delete-name"></p><p id="directory-delete-error" hidden role="alert"></p><footer class="directory-dialog-actions"><button class="button secondary" type="button" data-delete-cancel><?= esc(lang('UI.cancel')) ?></button><button class="button destructive" type="button" data-delete-confirm><?= esc(lang('Studio.delete')) ?></button></footer></dialog>
<script type="application/json" id="directory-config"><?= json_encode($directory,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script>
<?php if(!$inventory): ?><?= view('patient/partials/studio_intake_dialog',['studioIcon'=>$studioIcon]) ?><?php endif ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-directory.js') ?>?v=<?= esc(asset_version('assets/js/studio-directory.js')) ?>" defer></script><?= $this->endSection() ?>
