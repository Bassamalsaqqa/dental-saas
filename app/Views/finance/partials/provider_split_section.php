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
?>

<?php if (isset($providerDraft['provider_recovery'])): ?>
<input type="hidden" name="provider_recovery_pending" value="<?= esc($providerDraft['provider_recovery'], 'attr') ?>">
<p role="alert" data-provider-retry><?= esc(lang('Finance.providerRecovery')) ?></p>
<fieldset disabled data-provider-recovery="<?= count($providerRows) ?>">
<?php endif ?>
<div data-provider-split-section
     data-context-split-rows="<?= esc(json_encode($providerRows, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), 'attr') ?>"
     data-context-split-date="<?= esc(date('Y-m-d')) ?>"
     class="context-provider-section context-field-stack">
    <div >
        <div>
            <h4 >

                <?= lang('Finance.providerSplit') ?>
            </h4>
        </div>
        <label >
            <input type="checkbox" id="<?= esc($fieldId('providerSplitEnabled')) ?>" name="provider_split_enabled" value="1"  <?= $splitEnabled ? 'checked' : '' ?>>
            <div id="<?= esc($fieldId('providerSplitTrack')) ?>" class="toggle-track">
                <div id="<?= esc($fieldId('providerSplitDot')) ?>" class="toggle-dot"></div>
            </div>
            <span ><?= lang('Finance.enable') ?></span>
        </label>
    </div>

    <div id="<?= esc($fieldId('providerSplitFields')) ?>" class="<?= $splitEnabled ? 'context-field-stack' : 'hidden context-field-stack' ?>">
        <dl class="context-finance-summary"><?php foreach(['splitGrossPreview'=>'transactionBasis','splitProviderPreview'=>'totalProviderCompensation','splitClinicPreview'=>'clinicNet'] as $id=>$label): ?><div><dt><?= esc(lang('Finance.'.$label)) ?></dt><dd id="<?= esc($fieldId($id)) ?>">0.00</dd></div><?php endforeach; ?></dl>

        <div >
            <p ><?= lang('Finance.providerSplit') ?></p>
            <button type="button" id="<?= esc($fieldId('addProviderAllocationBtn')) ?>" >
                <?= lang('Finance.addProviderAllocation') ?>
            </button>
        </div>

        <div id="<?= esc($fieldId('providerAllocationsList')) ?>" class="context-field-stack"></div>
        <template data-provider-allocation-template>
<div class="provider-allocation-row context-field-stack">
                <input type="hidden" name="provider_payout_id[]" value="">
                <input type="hidden" name="provider_mark_paid_now[]" class="provider-mark-paid-input" value="0">

                <div >
                    <div>
                        <p ><?= esc(lang('Finance.providerType')) ?></p>
                        <p class="provider-row-share-label"><?= esc(lang('Finance.allocationShare')) ?>: <span class="provider-row-share-value">0.00</span></p>
                    </div>
                    <button type="button" class="provider-remove-row">
                        <?= esc(lang('Finance.removeAllocation')) ?>
                    </button>
                </div>

                <div class="context-field-grid">
                    <div >
                        <label ><?= lang('Finance.providerType') ?></label>
                        <select name="provider_type[]" data-force-select2 data-allow-clear="false" class="provider-type-select">
                            <option value="user" ><?= lang('Finance.clinicUser') ?></option>
                            <option value="guest" ><?= lang('Finance.guestProvider') ?></option>
                        </select>
                    </div>
                    <div class="provider-user-wrap">
                        <label ><?= lang('Finance.providerUser') ?></label>
                        <select name="provider_user_id[]" data-force-select2 data-allow-clear="false" class="provider-user-select">
                            <option value=""><?= esc(lang('Finance.selectUser')) ?></option>
                            <?php foreach ($providerOptions as $providerOption): ?>
                                <option value="<?= esc((string) $providerOption['id']) ?>"><?= esc($providerOption['label'] . ' · #' . $providerOption['id']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="provider-guest-wrap hidden">
                        <label ><?= lang('Finance.guestProviderName') ?></label>
                        <input type="text" name="provider_name_snapshot[]" value="" class="provider-guest-input" placeholder="<?= esc(lang('Finance.guestProviderPlaceholder')) ?>">
                    </div>
                </div>

                <div class="context-field-grid">
                    <div >
                        <label ><?= lang('Finance.splitMode') ?></label>
                        <select name="provider_split_mode[]" data-force-select2 data-allow-clear="false" class="provider-split-mode">
                            <option value="percent" ><?= lang('Finance.percentage') ?></option>
                            <option value="fixed" ><?= lang('Finance.fixedAmount') ?></option>
                        </select>
                    </div>
                    <div >
                        <label ><?= lang('Finance.splitValue') ?></label>
                        <input type="number" name="provider_split_value[]" value="" step="0.01" min="0" class="provider-split-value" aria-label="<?= esc(lang('Finance.splitValue'), 'attr') ?>">
                    </div>
                </div>

                <div >
                    <label ><?= lang('Finance.allocationNotes') ?></label>
                    <textarea name="provider_split_notes[]" rows="2" ></textarea>
                </div>

                <div class="context-field-stack">
                    <label class="provider-pay-toggle">
                        <input type="checkbox" class="provider-paid-toggle" >
                        <span class="toggle-track" aria-hidden="true">
                            <span class="toggle-dot"></span>
                        </span>
                        <span class="provider-pay-toggle-copy">
                            <span class="provider-pay-toggle-title"><?= lang('Finance.markProviderPaidNow') ?></span>
                            <span class="provider-pay-toggle-hint"><?= esc(lang('Finance.paidAmount')) ?> + <?= esc(lang('Finance.method')) ?> + <?= esc(lang('Finance.paidDate')) ?></span>
                        </span>
                    </label>

                    <div class="provider-paid-fields hidden context-field-grid">
                        <div >
                            <label ><?= lang('Finance.paidAmount') ?></label>
                            <div >
                                <input type="number" name="provider_paid_amount[]" value="" step="0.01" min="0" class="provider-paid-amount w-full <?= !empty($is_rtl) ? 'pr-10 pl-10' : 'pl-10 pr-10' ?> py-3 bg-white border-2 border-gray-200 rounded-xl">
                                <div class="absolute inset-y-0 <?= !empty($is_rtl) ? 'right-0 pr-4' : 'left-0 pl-4' ?> flex items-center pointer-events-none"><span ><?= esc(getCurrencySymbol()) ?></span></div>
                            </div>
                        </div>
                        <div >
                            <label ><?= lang('Finance.method') ?></label>
                            <select name="provider_paid_method[]" data-force-select2 data-allow-clear="false" class="provider-paid-method"><option value=""><?= esc(lang('Finance.selectMethod')) ?></option>
                                <option value="cash" ><?= lang('Finance.cash') ?></option>
                                <option value="card" ><?= lang('Finance.card') ?></option>
                                <option value="bank_transfer" ><?= lang('Finance.bankTransfer') ?></option>
                                <option value="check" ><?= lang('Finance.check') ?></option>
                                <option value="other" ><?= lang('Finance.other') ?></option>
                            </select>
                        </div>
                        <div >
                            <label ><?= lang('Finance.paidDate') ?></label>
                            <input type="text" name="provider_paid_date[]" data-clinic-date="1" value="<?= esc(date('Y-m-d')) ?>" class="provider-paid-date">
                        </div>
                    </div>
                </div>
            </div>
        </template>
    </div>
</div>
<?php if (isset($providerDraft['provider_recovery'])): ?></fieldset><?php endif ?>
