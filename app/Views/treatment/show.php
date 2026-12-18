<?php
use App\Libraries\TreatmentTimeline;

helper('asset');include APPPATH.'Views/layouts/partials/view_permissions.php';include APPPATH.'Views/layouts/partials/studio_icons.php';
$isRtl = !empty($is_rtl);
$tr = static fn(string $key, array $params = []) => lang('Treatment.' . $key, $params);
$doctorName = $treatment['treating_name_snapshot'] ?? '';
$creator = trim(($treatment['creator_first_name'] ?? '') . ' ' . ($treatment['creator_last_name'] ?? ''));
$patientName = trim(($treatment['first_name'] ?? '') . ' ' . ($treatment['last_name'] ?? ''));
$statusRaw = $treatment['status'] ?? null;
$statusLabel = TreatmentTimeline::status($statusRaw);
$typeKey=(string)($treatment['treatment_type']??'');
$typeLabel = \App\Libraries\TreatmentCatalog::displayName($typeKey);
$chargeLine = $charge_line ?? null;
$chargeLineId = (int) ($chargeLine['id'] ?? 0);
$chargeLineAmount = (float) ($chargeLine['net_production_amount'] ?? 0);
$chargeLineCurrency = (string) ($chargeLine['currency'] ?? '');
$chargeLineIsOpen = empty($charge_protected) && $chargeLineId > 0 && \App\Models\ClinicalChargeLineModel::isOpen($chargeLine);
$treatmentReturnTarget = 'treatment/' . (int) ($treatment['id'] ?? 0);
$billThisTreatmentUrl = $chargeLineIsOpen && in_array($chargeLineCurrency, \App\Services\ClinicalChargeLineService::CURRENCIES, true) && !empty($treatment['patient_id'])
    ? workflow_context_url('finance/create?patient_id=' . (int) $treatment['patient_id'] . '&transaction_type=invoice&clinical_charge_line_ids[]=' . $chargeLineId, $treatmentReturnTarget)
    : '';
$linkedInvoiceUrl = !empty($chargeLine['finance_id'])
    ? workflow_context_url('finance/' . (int) $chargeLine['finance_id'], $treatmentReturnTarget)
    : '';
$treatmentFinancePatient = !empty($treatment['patient_id']) ? [
    'id' => (int) $treatment['patient_id'],
    'first_name' => (string) ($treatment['first_name'] ?? ''),
    'last_name' => (string) ($treatment['last_name'] ?? ''),
    'patient_id' => (string) ($treatment['patient_number'] ?? $treatment['patient_id'] ?? ''),
    'phone' => (string) ($treatment['phone'] ?? ''),
] : null;
$invoiceableChargeLines = $chargeLineIsOpen && is_array($chargeLine) ? [$chargeLine] : [];
$invoiceableChargeLineIds = $chargeLineId > 0 ? [$chargeLineId] : [];
$moneyTrail = $money_trail ?? [];
$moneySummary = $moneyTrail['summary'] ?? [];
$billingStateLabel = $chargeLineId <= 0
    ? $tr('no_charge_captured')
    : ($chargeLineIsOpen ? $tr('not_billed_yet') : $tr('already_billed'));
if (!empty($charge_protected) && (!$chargeLine || \App\Models\ClinicalChargeLineModel::isOpen($chargeLine))) {
    $billingStateLabel = $tr('charge_history_locked');
}
$procedureLifecycle = $procedure_lifecycle ?? null;
$procedureStatus = strtolower((string) ($procedureLifecycle['status'] ?? ''));
$procedureStatusLabel = $procedureStatus !== '' ? $tr('procedure_status_' . $procedureStatus) : '';
if ($procedureStatus !== '' && $procedureStatusLabel === 'Treatment.procedure_status_' . $procedureStatus) {
    $procedureStatusLabel = ucfirst(str_replace('_', ' ', $procedureStatus));
}
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-settings.css') ?>?v=<?= esc(asset_version('assets/css/studio-settings.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-clinical-record.css') ?>?v=<?= esc(asset_version('assets/css/studio-clinical-record.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="clinical-record-workspace"><header class="record-heading"><div><h1><?= esc(\App\Libraries\TreatmentCatalog::recordName($treatment) ?: $tr('treatment_details')) ?></h1><p><?= esc($patientName).' · '.esc($treatment['patient_number']??'').' · '.esc($treatment['treatment_id']??'') ?></p></div><nav class="clinical-actions"><a class="button secondary" href="<?= esc(workflow_back('treatments',$return_to??null),'attr') ?>"><?= esc($tr('back')) ?></a><?php if($v4Can('treatments','edit')): ?><a class="button secondary" href="<?= esc(workflow_context_url('treatment/'.(int)$treatment['id'].'/edit',$return_to??null),'attr') ?>"><?= esc($tr('edit_treatment')) ?></a><?php endif; ?><?php if($v4Can('treatments','view')): ?><?= view('components/clinical_print', ['printPath'=>'treatment/'.(int)$treatment['id']]) ?><?php endif; ?><?php if($v4Can('treatments','delete')): ?><button class="button destructive" type="button" data-clinical-command="delete" data-url="<?= base_url('treatment/'.(int)$treatment['id']) ?>" data-method="DELETE" data-confirm="<?= esc($tr('confirm_delete_treatment'),'attr') ?>"><?= esc($tr('delete_treatment')) ?></button><?php endif; ?></nav></header>
<?php if(session('error')): ?><p class="form-notice form-notice--error" role="alert"><?= esc(session('error')) ?></p><?php endif; ?>
<dl class="clinical-context-strip"><?php foreach([[$tr('patient'),$patientName],[$tr('status'),$statusLabel],[$tr('tooth_number'),$treatment['tooth_number']??'—'],[$tr('start_date'),TreatmentTimeline::date($treatment['start_date']??null)]] as [$label,$value]): ?><div><dt><?= esc($label) ?></dt><dd><?= esc($value) ?></dd></div><?php endforeach; ?></dl>
<div class="clinical-record-layout"><div class="clinical-record-narrative"><section class="record-panel"><header><h2><?= esc($tr('treatment_description')) ?></h2></header><p class="clinical-narrative clinical-primary-narrative"><?= esc($treatment['treatment_description']??$tr('no_description_provided')) ?></p><?php if(!empty($treatment['treatment_notes'])): ?><section class="clinical-history-entry"><h3><?= esc($tr('treatment_notes')) ?></h3><p class="clinical-narrative"><?= esc($treatment['treatment_notes']) ?></p></section><?php endif; ?></section>
<?php if(!empty($usage_records)): ?><section class="record-panel"><header><h2><?= esc($tr('inventory_usage')) ?></h2></header><table class="studio-grid" data-grid-widths="18,40,17,25"><thead><tr><?php foreach(['date','items_used','cost','notes'] as $key): ?><th scope="col"><?= esc($tr($key)) ?></th><?php endforeach; ?></tr></thead><tbody><?php foreach($usage_records as $usage):$items=json_decode($usage['items_used']??'[]',true);$itemList=[];if(is_array($items))foreach($items as $item)$itemList[]=($item['item_name']??'Item').' ×'.($item['quantity_used']??0); ?><tr><td><?= !empty($usage['usage_date'])?esc(formatDate($usage['usage_date'])):'—' ?></td><td><?= esc(implode(', ',$itemList)) ?></td><td><?= esc(formatCurrency((float)($usage['total_cost']??0))) ?></td><td><?= esc($usage['notes']??'') ?></td></tr><?php endforeach; ?></tbody></table></section><?php endif; ?>
<section class="record-panel"><header><h2><?= esc($tr('treatment_timeline')) ?></h2></header><dl class="settings-summary"><?php foreach([[$tr('treatment_type'),$typeLabel?:'—'],[lang('DoctorScheduleSettings.treating'),$doctorName?:'—'],[$tr('created_by'),$creator?:'—'],[$tr('completion_date'),TreatmentTimeline::completion($treatment['completion_date']??null)],[$tr('end_date'),TreatmentTimeline::date($treatment['end_date']??null)],[$tr('last_updated'),!empty($treatment['updated_at'])?formatDateTime($treatment['updated_at']):'—'],[$tr('estimated_duration'),TreatmentTimeline::duration($treatment['estimated_duration']??null)]] as [$label,$value]): ?><div><dt><?= esc($label) ?></dt><dd><?= esc($value) ?></dd></div><?php endforeach; ?></dl></section></div>
<aside class="clinical-record-context"><section class="record-panel clinical-next-work"><header><h2><?= esc($tr('treatment_overview')) ?></h2></header><nav class="clinical-workflow-actions"><a class="button secondary" href="<?= esc(workflow_context_url('patient/'.(int)$treatment['patient_id'],$treatmentReturnTarget),'attr') ?>"><?= esc($tr('back_to_patient')) ?></a><?php if(!empty($treatment['examination_id'])): ?><a class="button secondary" href="<?= esc(workflow_context_url('examination/'.(int)$treatment['examination_id'],$treatmentReturnTarget),'attr') ?>"><?= esc(lang('Examination.examination_details')) ?></a><?php endif; ?><?php if($statusRaw==='active'&&$v4Can('treatments','edit')): ?><button class="button primary" type="button" data-clinical-command="complete" data-method="POST" data-url="<?= base_url('treatment/'.(int)$treatment['id'].'/complete') ?>" data-confirm="<?= esc($tr('confirm_mark_completed'),'attr') ?>"><?= esc($tr('mark_as_completed')) ?></button><?php endif; ?></nav>
<?php if($procedureLifecycle): ?><section class="clinical-history-entry"><h3><?= esc($tr('procedure_lifecycle')) ?></h3><p class="clinical-record-status"><?= esc($procedureStatusLabel) ?></p><p class="clinical-money-help"><?= esc($tr('procedure_lifecycle_help')) ?></p><?php if(in_array($procedureStatus,['proposed','presented'],true)&&$v4Can('treatments','edit')): ?><form method="post" action="<?= base_url('treatment/'.(int)$treatment['id'].'/accept') ?>"><?= csrf_field() ?><input type="hidden" name="return_to" value="<?= esc($treatmentReturnTarget,'attr') ?>"><button class="button primary" type="submit"><?= esc($tr('accept_for_scheduling')) ?></button></form><?php elseif($procedureStatus==='accepted'&&$v4Can('appointments','create')): ?><a class="button primary" href="<?= base_url('appointment/create?'.http_build_query(['patient_id'=>(int)$treatment['patient_id'],'clinical_procedure_id'=>(int)$procedureLifecycle['id'],'appointment_type'=>'treatment','return_to'=>$treatmentReturnTarget])) ?>"><?= esc($tr('schedule_accepted_treatment')) ?></a><?php endif; ?></section><?php endif; ?></section>
<?php if ($v4Can('finance', 'view') || ($chargeLineIsOpen && $v4Can('finance', 'create'))): ?>
<section class="record-panel"><header><h2><?= esc($tr('patient_billing')) ?></h2></header><p class="clinical-note-message <?= $chargeLineIsOpen?'clinical-note-message--warning':'' ?>"><?= esc($billingStateLabel) ?></p><?php if($chargeLineId>0): ?><dl class="settings-summary"><div><dt><?= esc($tr('captured_charge')) ?></dt><dd><?= esc($chargeLine['procedure_name']??$treatment['treatment_name']??'') ?></dd></div><div><dt><?= esc($tr('tooth_number')) ?></dt><dd><?= esc($chargeLine['tooth_numbers']??'—') ?></dd></div><div><dt><?= esc(lang('Finance.amount')) ?></dt><dd dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($chargeLineAmount,$chargeLineCurrency)) ?></dd></div></dl><?php if($billThisTreatmentUrl!==''&&$v4Can('finance','create')): ?><a class="button primary" href="<?= esc($billThisTreatmentUrl,'attr') ?>"><?= esc($tr('create_invoice_from_treatment')) ?></a><?php elseif($linkedInvoiceUrl!==''&&$v4Can('finance','view')): ?><a class="button secondary" href="<?= esc($linkedInvoiceUrl,'attr') ?>"><?= esc($tr('open_linked_invoice')) ?></a><?php endif; ?><?php elseif(empty($charge_protected)&&$v4Can('treatments','edit')): ?><a class="button secondary" href="<?= esc(workflow_context_url('treatment/'.(int)$treatment['id'].'/edit',$return_to??null),'attr') ?>"><?= esc($tr('edit_to_capture_charge')) ?></a><?php endif; ?></section>
<?php endif; ?>
</aside></div>
<?php if ($v4Can('finance', 'view')): ?>
<?= view('components/studio_money_trail',['money_trail'=>$money_trail??[],'is_rtl'=>$isRtl,'return_to'=>$treatmentReturnTarget,'patient_id'=>(int)$treatment['patient_id']]) ?>
<?php endif; ?>
<dialog id="clinical-command-confirm" class="help-dialog" aria-labelledby="clinical-command-title"><header><h2 id="clinical-command-title"><?= esc(lang('Studio.confirmAction')) ?></h2><button type="button" class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header><div class="settings-confirm-body"><p data-clinical-confirm-message></p><p class="form-notice form-notice--error" data-clinical-confirm-error role="alert" hidden></p><footer><button type="button" class="button secondary" data-close><?= esc(lang('Studio.cancel')) ?></button><button type="button" class="button primary" data-clinical-confirm-go><?= esc(lang('Studio.confirmAction')) ?></button></footer></div></dialog>
<script type="application/json" id="clinical-command-config"><?= json_encode(['failed'=>lang('Inventory.stockOperationFailed'),'return'=>base_url('treatments')],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script></div>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-clinical-record.js') ?>?v=<?= esc(asset_version('assets/js/studio-clinical-record.js')) ?>" defer></script><?= $this->endSection() ?>
