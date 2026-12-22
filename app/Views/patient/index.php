<?php helper('asset'); include APPPATH.'Views/layouts/partials/view_permissions.php'; include APPPATH.'Views/layouts/partials/studio_icons.php'; ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-create-dialog.css') ?>?v=<?= esc(asset_version('assets/css/studio-create-dialog.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-directory.css') ?>?v=<?= esc(asset_version('assets/css/studio-directory.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$directoryType='patient';
$module='patients';
$directoryTitle=lang('UI.patientPatientRegistry');
$directory=[
 'requestDenied'=>lang('Studio.requestDenied'),'previousResults'=>lang('Studio.previousResults'),'type'=>$directoryType,'url'=>base_url('patient/get-data'),
 'statsUrl'=>base_url('patient/get-statistics'),
 'recordBase'=>base_url('patient/'),'appBase'=>rtrim(base_url(),'/').'/',
 'title'=>$directoryTitle,'locale'=>service('request')->getLocale(),
 'can'=>['view'=>$v4Can($module,'view'),'edit'=>$v4Can($module,'edit'),'delete'=>$v4Can($module,'delete'),'book'=>$v4Can('appointments','create'),'exam'=>$v4Can('examinations','create'),'treatment'=>$v4Can('treatments','create')],
 'selection'=>$directory_selection ?? null, 'focus'=>(int)($directory_focus ?? 0),
 'labels'=>[],
];
foreach(['loadingList','listFailed','emptyList','actions','delete','deleteFailed','openRecord','editRecord','book','examination','treatment','chart','status','registered','openPatientFile','shortEdit','phone','email','birth','gender','exams','recordId','exportFailed'] as $key)$directory['labels'][$key]=lang('Studio.'.$key);
$directory['statuses']=['active'=>lang('UI.patientStatusActive'),'inactive'=>lang('UI.patientStatusInactive'),'archived'=>lang('Studio.archived'),'pending'=>lang('UI.patientStatusPending')];
$directory['genders']=['male'=>lang('UI.patientMale'),'female'=>lang('UI.patientFemale'),'other'=>lang('UI.patientOther')];
$directory['headings']=[lang('UI.patientName'),lang('Studio.contactDetails'),lang('UI.patientStatus'),lang('Studio.registered'),lang('Studio.actions')];
?>
<header class="page-title-row registration-heading"><h1><?= esc($directoryTitle) ?></h1><div class="directory-heading-actions">
<?php if($v4Can($module,'create')): ?><a class="button primary" data-patient-create-open href="<?= base_url('patient/create?return_to=patients') ?>"><?= $studioIcon('plus') ?><?= esc(lang('Studio.register')) ?></a><?php endif; ?></div></header>
<?php if(session('error')): ?><div class="directory-error" role="alert"><?= esc(session('error')) ?></div><?php endif; ?>
<p id="directory-deleted" role="status" class="form-notice" hidden><?= esc(lang('Studio.noticePatientDeleted')) ?></p>
<section id="directory-panel" data-patient-context-url="<?= esc(base_url('patient'), 'attr') ?>" class="directory-panel" data-initial-loading="true" aria-label="<?= esc($directoryTitle,'attr') ?>">
<?php if (!empty($directory_expired)): ?>
    <p class="form-notice" role="status"><?= esc(lang('Studio.patientSearchExpired')) ?></p>
<?php endif ?>
<div class="directory-controls">
    <div class="directory-search">
        <label for="directory-search"><?= esc(lang('Studio.searchDirectory')) ?></label>
        <input id="directory-search" type="search" dir="auto" autocomplete="off" placeholder="<?= esc(lang('Studio.patientSearchHint'),'attr') ?>">
    </div>
    <button type="button" hidden class="button secondary" id="directory-options" aria-controls="directory-display" aria-expanded="false">
        <?= $studioIcon('filter') ?><?= esc(lang('Studio.displayAndExport')) ?>
    </button>
    <div id="directory-display">
        <div class="directory-control">
            <label for="directory-size"><?= esc(lang('Studio.pageSize')) ?></label>
            <select id="directory-size"><?php include APPPATH . 'Views/components/page_sizes.php'; ?></select>
        </div>
        <div class="directory-control">
            <label for="directory-sort"><?= esc(lang('Studio.sort')) ?></label>
            <select id="directory-sort">
                <option value="desc"><?= esc(lang('Studio.newest')) ?></option>
                <option value="asc"><?= esc(lang('Studio.oldest')) ?></option>
            </select>
        </div>
        <div class="directory-tools directory-export workspace-action-menu">
            <button type="button" class="button secondary" popovertarget="directory-export-menu"><?= esc(lang('Studio.currentPageExport')) ?></button>
            <nav id="directory-export-menu" popover="auto" data-studio-menu-panel>
                <button type="button" data-export="csv">CSV</button>
                <button type="button" data-export="print"><?= esc(lang('Studio.printPdf')) ?></button>
            </nav>
        </div>
    </div>
</div>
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
<section class="directory-summary" aria-label="<?= esc(lang('Studio.patientTotals'),'attr') ?>">
<?php foreach(['total_patients'=>'UI.patientTotalPatients','active_patients'=>'UI.patientActivePatients','new_patients'=>'Studio.patientNewThisMonth'] as $key=>$label): ?><div><strong data-stat="<?= esc($key,'attr') ?>">&mdash;</strong><span><?= esc(lang($label)) ?></span></div><?php endforeach; ?>
</section>
<dialog id="directory-actions" class="directory-drawer" aria-labelledby="directory-record-title"><header><h2 id="directory-record-title"></h2><button class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header><dl id="directory-record-facts"></dl><nav id="directory-record-actions"></nav></dialog>
<dialog id="directory-delete" class="help-dialog" aria-labelledby="directory-delete-title"
        aria-describedby="directory-delete-name"
        data-session="<?= esc(lang('Studio.commandSession'), 'attr') ?>"
        data-forbidden="<?= esc(lang('Studio.commandForbidden'), 'attr') ?>"
        data-disabled="<?= esc(lang('Studio.commandAccountDisabled'), 'attr') ?>"
        data-context="<?= esc(lang('Studio.contextChanged'), 'attr') ?>"
        data-unknown="<?= esc(lang('Studio.commandUnknown'), 'attr') ?>"
        data-stale="<?= esc(lang('Studio.recordNeedsReview'), 'attr') ?>"
        data-linked="<?= esc(lang('UI.patientLinkedRecords'), 'attr') ?>"
        data-unavailable="<?= esc(lang('Studio.recordUnavailable'), 'attr') ?>">
    <header>
        <h2 id="directory-delete-title"><?= esc(lang('Studio.deletePatientFile')) ?></h2>
        <button type="button" class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'), 'attr') ?>"><?= $studioIcon('close') ?></button>
    </header>
    <p id="directory-delete-name"><strong><bdi data-patient-name></bdi></strong><br><bdi dir="ltr" data-patient-identity></bdi></p>
    <p id="directory-delete-error" hidden role="alert" tabindex="-1"></p>
    <p data-delete-pending hidden role="status" tabindex="-1"><?= esc(lang('Studio.commandPending')) ?></p>
    <footer class="directory-dialog-actions">
        <button class="button secondary" type="button" data-delete-cancel data-close autofocus><?= esc(lang('UI.cancel')) ?></button>
        <button class="button destructive" type="button" data-delete-confirm><?= esc(lang('Studio.delete')) ?></button>
        <button class="button primary" type="button" data-command-review hidden><?= esc(lang('Studio.refreshPatientDirectory')) ?></button>
    </footer>
</dialog>
<script type="application/json" id="directory-config"><?= json_encode($directory,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script>
<?php if (!$v4Can('patients','create')): ?><?= view('patient/partials/create_form_script', ['contextOnly'=>true]) ?><?php endif ?>
<?= view('patient/partials/studio_intake_dialog',['studioIcon'=>$studioIcon]) ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-directory.js') ?>?v=<?= esc(asset_version('assets/js/studio-directory.js')) ?>" defer></script><?= $this->endSection() ?>
