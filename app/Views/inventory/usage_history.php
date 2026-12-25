<?php helper('asset');include APPPATH.'Views/layouts/partials/view_permissions.php';include APPPATH.'Views/layouts/partials/studio_icons.php';$tr=static fn(string $key,array $params=[])=>lang('Inventory.'.$key,$params); ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-directory.css') ?>?v=<?= esc(asset_version('assets/css/studio-directory.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-records.css') ?>?v=<?= esc(asset_version('assets/css/studio-records.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<header class="page-title-row registration-heading"><h1><?= esc($tr('usageHistory')) ?></h1><nav class="records-actions"><a class="button secondary" href="<?= esc(workflow_back('inventory',is_string(service('request')->getGet('return_to'))?service('request')->getGet('return_to'):null),'attr') ?>"><?= esc(lang('Studio.back')) ?></a><?php if($v4Can('inventory','edit')): ?><a class="button primary" href="<?= esc(workflow_context_url('inventory/usage','inventory/usage-history'),'attr') ?>"><?= esc($tr('recordUsage')) ?></a><?php endif; ?></nav></header>
<?php if(session('error')): ?><p class="form-notice form-notice--error" role="alert"><?= esc(session('error')) ?></p><?php endif; ?>
<section class="form-section records-surface"><div class="records-controls"><div class="form-field records-search"><label for="records-search"><?= esc(lang('Studio.searchDirectory')) ?></label><input type="search" id="records-search" autocomplete="off"></div><div class="form-field"><label for="records-size"><?= esc(lang('Studio.pageSize')) ?></label><select id="records-size"><?php include APPPATH . 'Views/components/page_sizes.php'; ?></select></div><button class="button secondary" type="button" data-records-csv>CSV</button><button class="button secondary" type="button" data-records-print><?= esc(lang('Studio.printPdf')) ?></button></div><p class="directory-error" data-records-error hidden role="alert"></p><button class="button secondary" type="button" data-records-retry hidden><?= esc(lang('Studio.retry')) ?></button>
<table data-stack-records data-grid-widths="12,15,16,14,13,10,20" class="studio-grid directory-table records-table" data-usage-history-source="<?= base_url('inventory/getUsageHistoryData') ?>"><thead><tr><?php foreach(['date','patient','treatment','itemsUsed','totalCost','recordedBy','actions'] as $key): ?><th scope="col" <?= $key==='actions'?'data-no-export':'' ?>><?= esc($tr($key)) ?></th><?php endforeach; ?></tr></thead><tbody></tbody></table></section>
<template id="usage-print"><?= view('components/clinical_print', ['printAction'=>'inventory/usage-print/0']) ?></template>
<dialog class="help-dialog records-dialog" id="usage-details" aria-labelledby="usage-details-title"><header><h2 id="usage-details-title"><?= esc($tr('usageHistory')) ?></h2><button class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header><div class="records-dialog-body"><p role="status" data-usage-message></p><dl data-usage-facts></dl><nav class="records-actions" data-usage-links></nav></div></dialog>
<script id="usage-config" type="application/json"><?= json_encode([
    'url' => base_url('inventory/usage-details/'),
    'print' => base_url('inventory/usage-print/'),
    'finance' => base_url('finance/'),
    'canFinance' => $v4Can('finance','view'),
    'viewDetails' => $tr('viewUsageDetails'),
    'loading' => lang('Studio.loadingList'),
    'failed' => lang('Studio.listFailed'),
    'unknownUnit' => lang('Finance.providerCurrencyUnknown'),
    'warning' => $tr('unreadableItems'),
    'financeLabel' => lang('UI.menuFinance'),
    'itemsLabel' => $tr('itemsUsed'),
    'quantityLabel' => $tr('quantity'),
    'unitCostLabel' => $tr('unitCost'),
    'totalLabel' => $tr('totalCost'),
    'fields' => [
        'patient' => $tr('patient'),
        'treatment_name' => $tr('treatment'),
        'treatment_reference' => $tr('treatmentReference'),
        'recorded_by_name' => $tr('recordedBy'),
        'usage_date' => $tr('date'),
        'total_cost' => $tr('totalCost'),
        'notes' => $tr('notes'),
    ],
], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script>
<script id="records-config" type="application/json"><?= json_encode(['unknown'=>lang('Studio.unknown'),'selected'=>lang('Studio.selectedCount'),'empty'=>lang('Studio.emptyList'),'summary'=>lang('Studio.listSummary'),'summaryEmpty'=>lang('Studio.listSummaryEmpty'),'filtered'=>lang('Studio.listFiltered'),'next'=>lang('Studio.next'),'previous'=>lang('Studio.previous'),'failed'=>lang('Studio.listFailed')],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-records.js') ?>?v=<?= esc(asset_version('assets/js/studio-records.js')) ?>" defer></script><?= $this->endSection() ?>
