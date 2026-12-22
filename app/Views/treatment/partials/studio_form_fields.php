<?php
$editing = !empty($editing);
$record = $editing ? ($treatment ?? []) : [];
$patient = $patients[0] ?? [];
$input = static fn(string $key, $fallback = '') => isset($treatmentDraft)
    ? ($treatmentDraft[$key] ?? $fallback)
    : old($key, $fallback, false);
$value = static fn(string $key, $fallback = '') => $input($key, $record[$key] ?? $fallback);
$tr = static fn(string $key) => lang('Treatment.'.$key);
$usageRows = $input('usage_items');
if (!is_array($usageRows) || !$usageRows) $usageRows = [['item_id'=>'', 'quantity'=>'']];
$unknownType = $editing && ($record['treatment_type'] ?? null) === '';
$selectedType = $value('treatment_type');
if ($unknownType && $selectedType === '') $selectedType = \App\Libraries\TreatmentCatalog::KEEP_UNKNOWN;
$usageEnabled = (bool) $input('usage_enabled', false);
$patientId = isset($treatmentDraft) ? (string) ($patient['id'] ?? '') : (string) $value('patient_id', $patient['id'] ?? '');
$supplementOnly = $editing && ($careMode ?? '') === 'supplement';
$fixedPatient = $supplementOnly || !$editing && (!empty($visit['id']) || !empty($selected_examination_id)) && !empty($patient['id']);
if ($fixedPatient) $patientId = (string) $patient['id'];
elseif (!empty($reselectPatient)) $patientId = '';
$needsDoctor = !$editing && empty($treatingDoctors);
$reviewDoctorDraft = $needsDoctor && ($reviewModalDraft ?? (isset($treatmentDraft) || old('description', null, false) !== null));
?>
<?= view('components/treating_doctor', [
    'setupPatient' => $patient, 'reviewDoctorDraft' => $reviewDoctorDraft, 'reviewModalDraft' => !empty($reviewModalDraft),
    'rosterUnavailable' => !isset($treatingDoctors),
    'doctors' => $treatingDoctors ?? [], 'visit' => $visit ?? null,
    'recoveredTreatingUserId' => $treatmentDraft['treating_user_id'] ?? null,
    'existing' => $editing ? $record : null, 'locked' => !empty($doctorLocked),
]) ?>
<?php if ($needsDoctor && !$reviewDoctorDraft) return; ?>
<?php if ($reviewDoctorDraft): ?><fieldset disabled class="studio-form"><?php endif ?>

<section class="form-section" id="treatment-patient" tabindex="-1"><header><h2><?= esc(lang('Studio.patientIdentity')) ?></h2></header><div class="form-field"><?php if ($fixedPatient): ?>
<input type="hidden" name="patient_id" value="<?= (int) $patientId ?>">
<strong><?= esc(trim(($patient['first_name'] ?? '').' '.($patient['last_name'] ?? '')) ?: '#'.(int) $patientId) ?></strong><?php if (!empty($patient['patient_id'])): ?> <bdi dir="ltr"><?= esc($patient['patient_id']) ?></bdi><?php endif ?>
<?php else: ?><label for="patientSelect"><?= esc($tr('select_patient_required')) ?></label><select id="patientSelect" name="patient_id" required data-studio-patient-picker data-show-patient-code data-no-phone="<?= esc(lang('UI.patientNoPhone'),'attr') ?>" data-url="<?= base_url('api/search/patients') ?>" data-search-empty="<?= esc(lang('Studio.searchEmpty'),'attr') ?>" data-search-loading="<?= esc(lang('Studio.loadingList'),'attr') ?>" data-search-failed="<?= esc(lang('Studio.searchFail'),'attr') ?>" data-placeholder="<?= esc($tr('search_patients_placeholder'),'attr') ?>"><option value=""><?= esc($tr('select_patient')) ?></option><?php if($patientId!==''): ?><option value="<?= esc($patientId,'attr') ?>" selected><?= esc((string)($patient['id']??'')===$patientId?trim(($patient['first_name']??'').' '.($patient['last_name']??'')).' · '.($patient['phone']??'').(!empty($patient['patient_id']) ? ' · '.$patient['patient_id'] : ''):lang('Studio.patientNumber',['id'=>$patientId])) ?></option><?php endif; ?></select><?php endif ?></div></section>
<?php if (!$needsDoctor): ?>
<?= view('components/clinical_alerts', ['alertPatientId' => $patientId, 'alertPicker' => !$fixedPatient]) ?>
<?php endif ?>
<?php if ($supplementOnly): ?>
    <input type="hidden" name="supplement_only" value="1">
    <section class="form-section">
        <header><h2><bdi><?= esc(\App\Libraries\TreatmentCatalog::recordName($record)) ?></bdi>
            · <?= esc($tr('tooth_number')) ?> <bdi dir="ltr"><?= esc($record['tooth_number'] ?? '—') ?></bdi></h2></header>
        <p dir="auto"><?= esc($record['treatment_description'] ?? '') ?></p>
        <p><?= esc(lang('ClinicalReview.locked')) ?></p>
    </section>
<?php else: ?>
<?php if (!$editing):
    $procedureIntent = $input('procedure_intent', 'planned');
    include __DIR__ . '/procedure_intent.php';
endif ?>
<section class="form-section">
    <header class="clinical-details-heading">
        <h2><?= esc($tr('treatment_details')) ?></h2>
        <span role="group" aria-labelledby="treatment-browse" data-treatment-shortcuts hidden>
            <span id="treatment-browse"><?= esc($tr('browse_procedures')) ?></span>
        </span>
    </header>
    <div class="treatment-core-fields">
        <div class="form-field">
            <?php include __DIR__ . '/treatment_catalog.php' ?>
            <?php if ($unknownType): ?><p class="form-notice"><?= esc($tr('historical_unknown_help')) ?></p><?php endif ?>
        </div>
        <div class="form-field"><label for="tooth_number"><?= esc($tr('tooth_number')) ?></label><input name="tooth_number" id="tooth_number" value="<?= esc($value('tooth_number',$selected_tooth_number??''),'attr') ?>" maxlength="10"></div><div class="form-field"><label for="start_date"><?= esc($tr('start_date_required')) ?></label><input type="date" name="start_date" id="start_date" value="<?= esc($value('start_date',date('Y-m-d')),'attr') ?>" required></div><div class="form-field"><label for="estimated_duration"><?= esc($tr('estimated_duration_days_required')) ?></label><input type="number" name="estimated_duration" id="estimated_duration" min="1" value="<?= esc($value('estimated_duration'),'attr') ?>" required></div></div>
<div class="form-field clinical-complaint"><label for="description"><?= esc($tr('treatment_description_required')) ?></label><textarea name="description" id="description" rows="4" required><?= esc($input('description',$record['treatment_description']??'')) ?></textarea></div><?php if($editing): ?><div class="form-field clinical-complaint"><label for="treatment_notes"><?= esc($tr('treatment_notes')) ?></label><textarea name="treatment_notes" id="treatment_notes" rows="3"><?= esc($value('treatment_notes')) ?></textarea></div><?php endif; ?></section>
<?php endif ?>
<section class="form-section"><?= view('treatment/partials/charge_line_fields',['treatmentDraft'=>$treatmentDraft??null,'validation'=>$validation??null,'clinic_providers'=>$clinic_providers??[],'charge_protected'=>$charge_protected??false,'charge_line'=>$charge_line??null,'id_prefix'=>$editing?'edit_treatment_charge':'create_treatment_charge','input_class'=>'']) ?></section>
<section class="form-section"><header class="clinical-details-heading"><h2><?= esc($tr('inventory_usage')) ?></h2><label class="clinical-switch"><input type="checkbox" name="usage_enabled" id="usageEnabled" value="1" <?= $usageEnabled?'checked':'' ?>><span><?= esc(lang('Examination.enable')) ?></span></label></header><div id="usageSection" <?= $usageEnabled?'':'hidden' ?>><div class="form-field treatment-usage-date"><label for="usage_date"><?= esc($tr('usage_date_required')) ?></label><input type="date" name="usage_date" id="usage_date" value="<?= esc($input('usage_date',date('Y-m-d')),'attr') ?>"></div><div id="usageItemsContainer"><?php foreach(array_values($usageRows) as $index=>$usage): ?><div class="usage-item treatment-usage-row">
<?php include APPPATH.'Views/treatment/partials/stock_picker.php'; ?>
<div class="form-field"><label for="usage-quantity-<?= $index ?>"><?= esc($tr('quantity_required')) ?></label><input id="usage-quantity-<?= $index ?>" type="number" min="1" name="usage_items[<?= $index ?>][quantity]" value="<?= esc($usage['quantity']??'','attr') ?>" class="quantity-input"></div><div class="form-field"><label for="usage-unit-<?= $index ?>"><?= esc($tr('unit_cost')) ?></label><input id="usage-unit-<?= $index ?>" class="unit-cost" readonly></div><div class="form-field"><label for="usage-total-<?= $index ?>"><?= esc($tr('total_cost')) ?></label><input id="usage-total-<?= $index ?>" class="total-cost" readonly></div><button type="button" class="button destructive" data-remove-usage><?= esc($tr('remove')) ?></button></div><?php endforeach; ?></div>
<div class="treatment-usage-footer"><button type="button" class="button secondary" id="addUsageItem"><?= esc($tr('add_item')) ?></button><div><span><?= esc($tr('total_cost')) ?></span><strong id="usageGrandTotal"></strong></div></div><div class="form-field"><label for="usage_notes"><?= esc($tr('optional_usage_notes_placeholder')) ?></label><textarea name="usage_notes" id="usage_notes" rows="3"><?= esc($input('usage_notes')) ?></textarea></div></div></section>
<script type="application/json" id="treatment-form-config"><?= json_encode(['symbol'=>settings()->getCurrencySymbol(),'position'=>settings()->get('currency_position','before')],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
<?php if ($reviewDoctorDraft): ?></fieldset><?php endif ?>
