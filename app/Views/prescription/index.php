<?php helper('asset');include APPPATH.'Views/layouts/partials/view_permissions.php';include APPPATH.'Views/layouts/partials/studio_icons.php';$tr=static fn(string $key,array $params=[])=>lang('Prescription.'.$key,$params); ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-directory.css') ?>?v=<?= esc(asset_version('assets/css/studio-directory.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-records.css') ?>?v=<?= esc(asset_version('assets/css/studio-records.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-care.css') ?>?v=<?= esc(asset_version('assets/css/studio-care.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-create-dialog.css') ?>?v=<?= esc(asset_version('assets/css/studio-create-dialog.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-clinical-form.css') ?>?v=<?= esc(asset_version('assets/css/studio-clinical-form.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-clinical-registry.css') ?>?v=<?= esc(asset_version('assets/css/studio-clinical-registry.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php $canCreate = $v4Can('prescriptions', 'create'); ?>
<header class="page-title-row registration-heading"><h1><?= esc(lang('UI.menuPrescriptions')) ?></h1><?php if ($canCreate && ($treatingDoctors ?? null) !== []): ?><a class="button primary" data-native-create="prescription-create-dialog" href="<?= base_url('prescription/create?return_to=prescriptions') ?>"><?= $studioIcon('plus') ?><?= esc($tr('new_prescription')) ?></a><?php endif; ?></header>
<?php $currentRegister = 'prescriptions'; require APPPATH.'Views/components/clinical_register_links.php'; ?>
<?php $retryModal = old('source_modal') === 'studio_prescription_create'; ?>
<?php if ($canCreate && (($treatingDoctors ?? null) === [] || (!isset($treatingDoctors) && $retryModal))): ?>
    <?= view('prescription/partials/studio_form_fields', array_merge($this->getData(), [
        'editing' => false, 'selected_patient' => $retryPatient ?? null,
        'reviewModalDraft' => $retryModal,
    ])) ?>
<?php endif ?>
<?php if ($canCreate && $retryModal && empty($treatingDoctors) && session('error')): ?>
    <p class="form-notice form-notice--error" role="alert"><?= esc(session('error')) ?></p>
<?php endif ?>
<?php if(!empty($error)): ?><p class="form-notice form-notice--error" role="alert"><?= esc($error) ?></p><?php endif; ?>
<dl class="prescription-counts">
    <?php foreach (['total_prescriptions'=>'Studio.rxTotal','active_prescriptions'=>'Prescription.status_active','expired_prescriptions'=>'Prescription.status_expired'] as $key=>$label): ?>
        <div><dt><?= esc(lang($label)) ?></dt><dd><?= (int)($$key ?? 0) ?></dd></div>
    <?php endforeach ?>
</dl>
<section class="form-section records-surface"><div class="records-controls"><div class="form-field records-search"><label for="records-search"><?= esc(lang('Studio.searchDirectory')) ?></label><input type="search" id="records-search" autocomplete="off"></div><div class="form-field"><label for="records-size"><?= esc(lang('Studio.pageSize')) ?></label><select id="records-size"><?php include APPPATH . 'Views/components/page_sizes.php'; ?></select></div><button class="button secondary" type="button" data-records-csv><?= esc(lang('Studio.exportCurrentRecords')) ?> · CSV</button><?php if ($v4Can('prescriptions','print')): ?><button class="button secondary" type="button" data-records-print><?= esc(lang('Studio.printPdf')) ?></button><?php endif ?></div><p class="directory-error" data-records-error role="alert" hidden></p><button class="button secondary" type="button" data-records-retry hidden><?= esc(lang('Studio.retry')) ?></button>
<?php if ($v4Can('prescriptions','print')): ?>
<template id="rx-print"><?= view('components/clinical_print', ['printPath' => 'prescription/0']) ?></template>
<?php endif ?>
<table data-stack-records data-grid-widths="12,18,19,12,11,9,19" class="studio-grid directory-table records-table"
    data-view="<?= esc(lang('Examination.view'), 'attr') ?>"
    <?php if ($v4Can('prescriptions','edit')): ?>data-edit="<?= esc(lang('UserRole.edit'), 'attr') ?>"<?php endif ?>
    data-rx-source="<?= base_url('prescription/get-prescriptions') ?>" data-record-base="<?= base_url('prescription/') ?>"><thead><tr><?php foreach(['prescriptionReference','patientIdentity','medicines','phone','prescribedOn','status','actions'] as $key): ?><th scope="col" <?= $key==='actions'?'data-no-export':'' ?>><?= esc(lang('Studio.'.$key)) ?></th><?php endforeach; ?></tr></thead><tbody></tbody></table></section>
<script id="records-config" type="application/json"><?= json_encode(['actions'=>lang('Studio.actions'),'statuses'=>['active'=>lang('Prescription.status_active'),'expired'=>lang('Prescription.status_expired'),'cancelled'=>lang('Prescription.status_cancelled'),'pending'=>lang('Prescription.status_pending')],'empty'=>lang('Studio.emptyList'),'summary'=>lang('Studio.listSummary'),'summaryEmpty'=>lang('Studio.listSummaryEmpty'),'filtered'=>lang('Studio.listFiltered'),'next'=>lang('Studio.next'),'previous'=>lang('Studio.previous'),'failed'=>lang('Studio.listFailed')],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script>
<?php if ($canCreate && !empty($treatingDoctors)): ?><?= view('components/studio_native_create_dialog', ['studioIcon'=>$studioIcon,'tenantCreate'=>true,'createId'=>'prescription-create-dialog','createFormId'=>'prescription-form','createTitle'=>lang('Prescription.create_prescription'),'createAction'=>base_url('prescription/store'),'createSource'=>'studio_prescription_create','createReturn'=>'prescriptions','createFields'=>'prescription/partials/studio_form_fields','createData'=>array_merge($this->getData(),['editing'=>false,'selected_patient'=>$retryPatient ?? null]),'createFullPage'=>base_url('prescription/create?return_to=prescriptions'),'createSubmit'=>lang('Prescription.create_prescription')]) ?>
<script src="<?= base_url('assets/js/studio-patient-picker.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-picker.js')) ?>" defer></script><script src="<?= base_url('assets/js/studio-prescriptions.js') ?>?v=<?= esc(asset_version('assets/js/studio-prescriptions.js')) ?>" defer></script><?php endif ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-records.js') ?>?v=<?= esc(asset_version('assets/js/studio-records.js')) ?>" defer></script><?= $this->endSection() ?>
