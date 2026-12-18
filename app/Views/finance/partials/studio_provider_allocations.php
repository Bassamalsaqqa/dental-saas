<?php
$providerRows = [];
$draftValue = static fn ($key, $default = null) => $providerDraft[$key] ?? $default;
$oldTypes = $draftValue('provider_type');
if (is_array($oldTypes)) {
    foreach ($oldTypes as $index => $type) {
        $providerRows[] = [
            'id' => $draftValue('provider_payout_id')[$index] ?? '',
            'provider_type' => $type ?: 'user',
            'provider_user_id' => $draftValue('provider_user_id')[$index] ?? '',
            'provider_name_snapshot' => $draftValue('provider_name_snapshot')[$index] ?? '',
            'split_mode' => $draftValue('provider_split_mode')[$index] ?? 'percent',
            'split_value' => $draftValue('provider_split_value')[$index] ?? '',
            'notes' => $draftValue('provider_split_notes')[$index] ?? '',
            'amountSubmitted' => isset($draftValue('provider_paid_amount')[$index]),
            'mark_paid_now' => ($draftValue('provider_mark_paid_now')[$index] ?? '0') === '1',
            'provider_paid_amount' => $draftValue('provider_paid_amount')[$index] ?? '',
            'provider_paid_method' => $draftValue('provider_paid_method')[$index] ?? 'cash',
            'provider_paid_date' => $draftValue('provider_paid_date')[$index] ?? date('Y-m-d'),
        ];
    }
} elseif (!empty($provider_payouts)) {
    foreach (($provider_payouts ?? []) as $row) {
        $providerRows[] = [
            'id' => $row['id'] ?? '',
            'provider_type' => $row['provider_type'] ?? 'user',
            'provider_user_id' => $row['provider_user_id'] ?? '',
            'provider_name_snapshot' => $row['provider_name_snapshot'] ?? '',
            'split_mode' => $row['split_mode'] ?? 'percent',
            'split_value' => $row['split_value'] ?? '',
            'notes' => $row['notes'] ?? '',
            'mark_paid_now' => false,
            'provider_paid_amount' => '',
            'provider_paid_method' => 'cash',
            'provider_paid_date' => date('Y-m-d'),
        ];
    }
}

if (empty($providerRows)) {
    $providerRows[] = [
        'id' => '',
        'provider_type' => 'user',
        'provider_user_id' => '',
        'provider_name_snapshot' => '',
        'split_mode' => 'percent',
        'split_value' => '',
        'notes' => '',
        'mark_paid_now' => false,
        'provider_paid_amount' => '',
        'provider_paid_method' => 'cash',
        'provider_paid_date' => date('Y-m-d'),
    ];
}

$splitEnabled = $draftValue('provider_split_enabled', !$draftValue('provider_split_version') && !empty($provider_payouts) ? '1' : '');
$idPrefix = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($id_prefix ?? ''));
$fieldId = static function (string $id) use ($idPrefix): string {
    return $idPrefix !== '' ? $idPrefix . '_' . $id : $id;
};
$providerOptions = [];
foreach (($clinic_providers ?? []) as $provider) {
    $providerOptions[] = [
        'id' => (int) ($provider['id'] ?? 0),
        'label' => trim((string) (($provider['first_name'] ?? '') . ' ' . ($provider['last_name'] ?? ''))),
    ];
}
// A former member belongs only to their recorded row, never to the shared option list.
$persisted = array_column($provider_payouts ?? [], null, 'id');
$active = array_column($providerOptions, null, 'id');
foreach ($providerRows as $index => $candidate) {
    $record = $persisted[$candidate['id']] ?? null;
    $staff = (string) ($record['provider_user_id'] ?? '');
    if ($candidate['provider_type'] === 'user' && ($record['provider_type'] ?? '') === 'user'
        && (int) $staff > 0 && $staff === (string) $candidate['provider_user_id'] && !isset($active[$staff])) {
        $label = trim((string) ($record['provider_name_snapshot'] ?? ''));
        $providerRows[$index]['historicalLabel'] = $label !== '' ? $label : lang('Finance.previousProvider', [$staff]);
    }
}
?>
<?php $baseCurrency = $base_currency ?? settings()->get('currency', 'ILS'); ?>
<?php if (isset($providerDraft['provider_context'])): ?>
<p role="alert" tabindex="-1" hidden data-provider-cleared
    data-recovery-patient="<?= esc($providerDraft['provider_context']['patient'], 'attr') ?>"
    data-recovery-type="<?= esc($providerDraft['provider_context']['type'], 'attr') ?>"><?= esc(lang('Finance.providerCleared')) ?></p>
<?php endif ?>
<?php if (isset($providerDraft['provider_recovery'])): ?>
<input type="hidden" name="provider_recovery_pending" value="<?= esc($providerDraft['provider_recovery'], 'attr') ?>">
<p role="alert" data-provider-retry><?= esc(lang('Finance.providerRecovery')) ?></p>
<fieldset disabled data-provider-recovery="<?= count($providerRows) ?>">
<?php endif ?>
<section class="finance-provider-section" data-provider-split-section data-provider-rows="<?= esc(json_encode($providerRows,JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT),'attr') ?>" data-provider-date="<?= esc(date('Y-m-d'),'attr') ?>" data-provider-currency="<?= esc($baseCurrency,'attr') ?>"><header><div><h2><?= esc(lang('Finance.providerSplit')) ?></h2><p class="form-help"><?= esc(lang('Finance.providerBasisHelp')) ?></p></div><label class="finance-inline-check"><input type="checkbox" id="<?= esc($fieldId('providerSplitEnabled')) ?>" name="provider_split_enabled" value="1" <?= $splitEnabled?'checked':'' ?>><span><?= esc(lang('Finance.addProviderShare')) ?></span></label></header><div id="<?= esc($fieldId('providerSplitFields')) ?>" class="<?= $splitEnabled?'':'hidden' ?>"><dl class="finance-provider-totals"><?php foreach(['splitGrossPreview'=>'transactionBasis','splitProviderPreview'=>'totalProviderCompensation','splitClinicPreview'=>'clinicNet'] as $id=>$label): ?><div><dt><?= esc(lang('Finance.'.$label)) ?></dt><dd id="<?= esc($fieldId($id)) ?>">0.00</dd></div><?php endforeach; ?></dl><button type="button" class="button secondary" id="<?= esc($fieldId('addProviderAllocationBtn')) ?>"><?= esc(lang('Finance.addProviderAllocation')) ?></button><div id="<?= esc($fieldId('providerAllocationsList')) ?>" class="finance-provider-list"></div>
<template data-provider-allocation-template><section class="provider-allocation-row"><input type="hidden" name="provider_payout_id[]" value=""><input type="hidden" name="provider_mark_paid_now[]" class="provider-mark-paid-input" value="0"><header><p class="provider-row-share-label"><?= esc(lang('Finance.allocationShare')) ?>: <strong class="provider-row-share-value">0.00</strong></p><button type="button" class="provider-remove-row button destructive"><?= esc(lang('Finance.removeAllocation')) ?></button></header><div class="form-grid">
<div class="form-field"><label><?= esc(lang('Finance.providerType')) ?><select name="provider_type[]" class="provider-type-select"><option value="user"><?= esc(lang('Finance.clinicUser')) ?></option><option value="guest"><?= esc(lang('Finance.guestProvider')) ?></option></select></label></div>
<div class="provider-user-wrap form-field"><label><?= esc(lang('Finance.providerUser')) ?><select name="provider_user_id[]" class="provider-user-select"><option value=""><?= esc(lang('Finance.selectUser')) ?></option><?php foreach($providerOptions as $option): ?><option value="<?= (int)$option['id'] ?>"><?= esc($option['label'].' · #'.$option['id']) ?></option><?php endforeach; ?></select></label></div><div class="provider-guest-wrap form-field hidden"><label><?= esc(lang('Finance.guestProviderName')) ?><input type="text" name="provider_name_snapshot[]" class="provider-guest-input"></label></div>
<div class="form-field"><label><?= esc(lang('Finance.splitMode')) ?><select name="provider_split_mode[]" class="provider-split-mode"><option value="percent"><?= esc(lang('Finance.percentage')) ?></option><option value="fixed"><?= esc(lang('Finance.fixedAmount')) ?></option></select></label></div><div class="form-field"><label><?= esc(lang('Finance.splitValue')) ?><input type="number" name="provider_split_value[]" step="0.01" min="0" value="" class="provider-split-value"></label></div><div class="form-field form-field--wide"><label><?= esc(lang('Finance.allocationNotes')) ?><textarea name="provider_split_notes[]" rows="2"></textarea></label></div></div>
<div class="finance-provider-payment"><label class="provider-pay-toggle finance-inline-check"><input type="checkbox" class="provider-paid-toggle"><span><?= esc(lang('Finance.markProviderPaidNow')) ?></span></label><div class="provider-paid-fields form-grid hidden"><div class="form-field"><label><?= esc(lang('Finance.paidAmount')) ?><input type="number" name="provider_paid_amount[]" step="0.01" min="0" class="provider-paid-amount"></label></div><div class="form-field"><label><?= esc(lang('Finance.method')) ?><select name="provider_paid_method[]" class="provider-paid-method"><option value=""><?= esc(lang('Finance.selectMethod')) ?></option><?php foreach(['cash'=>'cash','card'=>'card','bank_transfer'=>'bankTransfer','check'=>'check','other'=>'other'] as $value=>$label): ?><option value="<?= $value ?>"><?= esc(lang('Finance.'.$label)) ?></option><?php endforeach; ?></select></label></div><div class="form-field"><label><?= esc(lang('Finance.paidDate')) ?><input type="date" name="provider_paid_date[]" value="<?= esc(date('Y-m-d'),'attr') ?>" class="provider-paid-date" dir="ltr"></label></div></div></div></section></template></div>
<?php if (!empty($versionedEdit)): ?>
<fieldset hidden disabled data-provider-version>
<input type="hidden" name="provider_split_version" value="<?= esc($draftValue('provider_split_version', \App\Services\FinanceMutationService::allocationVersion($provider_payouts)), 'attr') ?>">
</fieldset>
<?php endif ?>
</section>
<?php if (isset($providerDraft['provider_recovery'])): ?></fieldset><?php endif ?>
<script src="<?= base_url('assets/js/studio-provider-allocations.js') ?>?v=<?= esc(asset_version('assets/js/studio-provider-allocations.js')) ?>" defer></script>
