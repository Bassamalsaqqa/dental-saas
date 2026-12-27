<?php helper('asset'); ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-corrections.css') ?>?v=<?= esc(asset_version('assets/css/studio-corrections.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php $tr = static fn(string $key) => lang('InvoiceCorrections.' . $key); $invoiceId = (int) $invoice['id']; ?>

<div class="ic-wrap"<?php if (isset($languageRetry)): ?> data-transfer-retry="<?= esc($languageRetry, 'attr') ?>"<?php endif ?> dir="<?= service('request')->getLocale() === 'ar' ? 'rtl' : 'ltr' ?>">
<header class="ic-heading"><div><h1><?= esc($tr('title')) ?></h1></div><a class="button secondary" href="<?= esc(site_url('finance/'.$invoiceId),'attr') ?>"><?= esc($tr('back')) ?></a></header>
<div class="ic-note ic-warning"><?= esc($tr('operationalNotice')) ?></div>
<?php if (isset($transferDraft)): ?><div class="ic-note ic-error" role="alert"><?= esc($tr('rejected')) ?></div><?php endif ?>
<?php if (session()->getFlashdata('correction_error')): ?><div class="ic-note ic-error" role="alert"><?= esc(session()->getFlashdata('correction_error')) ?></div><?php endif ?>
<?php if (session()->getFlashdata('correction_success')): ?><div class="ic-note" role="status"><?= esc(session()->getFlashdata('correction_success')) ?></div><?php endif ?>
<section class="ic-card ic-original" aria-labelledby="ic-original">
<h2 id="ic-original"><?= esc($tr('invoice')) ?> <bdi><?= esc($invoice['transaction_id'] ?? $invoiceId) ?></bdi></h2>
<?php if (!$canPrice): ?><p class="ic-help"><?= esc($tr('accountingBasis')) ?></p><?php endif ?>
<dl class="ic-grid">
<?php foreach (['currentPrice'=>'corrected_charge', 'settled'=>'effective_settlement', 'remaining'=>'remaining_base', 'patientCredit'=>'patient_credit_base'] as $label=>$key): if ($label === 'patientCredit' && empty($position['patient_credit_cents'])) continue; ?>
<div><dt><?= esc($tr($label)) ?></dt><dd><bdi dir="ltr"><?= esc($position[$key].' '.($bookedUnit ?? lang('Finance.providerCurrencyUnknown'))) ?></bdi></dd></div>
<?php endforeach ?>
<?php if (!$canPrice): ?><div><dt><?= esc($tr('currency')) ?></dt><dd><bdi><?= esc($invoice['currency'] ?? '') ?> / <?= esc(\App\Services\FinanceWebMoney::rate($invoice['exchange_rate'] ?? null)) ?></bdi></dd></div><?php endif ?>
</dl>
</section>
<?php
$affectedCharges = $sourceReview['charges'] ?? [];
$requested = isset($requestedCharge);
$invalidRequest = $requested && (!is_string($requestedCharge) || !isset($priceLines[$requestedCharge])
    || (isset($sourceReview) && !in_array((int)$requestedCharge, $affectedCharges, true)));
?>
<?php if (!empty($sourceReview['direct']) || $affectedCharges): ?>
    <p class="ic-note ic-warning"><?= esc(lang('Finance.clinicalDebtReview')) ?></p>
<?php endif ?>
<?php if ($requested && !$canPrice): ?>
    <p class="ic-note ic-warning"><?= esc($tr('reviewTarget')) ?></p>
    <a class="button secondary" href="<?= esc(site_url('finance/'.$invoiceId.'/corrections'), 'attr') ?>"><?= esc($tr('reviewInvoice')) ?></a>
<?php elseif ($canWrite && ($canPrice || $position['corrected_charge_cents'] > 0) && $invoice['payment_status'] !== 'cancelled'): ?>
<?php if (!empty($sources)): ?>
<section class="ic-card">
    <h2><?= esc($tr('clinicalSource')) ?></h2>
    <?php foreach ($sources as $url=>$label): ?>
        <a class="button secondary" href="<?= esc($url,'attr') ?>"><?= esc($label) ?></a>
    <?php endforeach ?>
</section>
<?php elseif (!empty($transferAmount)): ?>
<details class="ic-card" <?= isset($transferDraft) ? 'open' : '' ?>><summary><?= esc($tr('move')) ?></summary>
<form id="ic-transfer" autocomplete="off" method="post"
    data-title="<?= esc(lang('Studio.discardTitle'), 'attr') ?>" data-help="<?= esc(lang('Studio.discardHelp'), 'attr') ?>"
    data-stay="<?= esc(lang('Studio.keepEditing'), 'attr') ?>" data-discard="<?= esc(lang('Studio.discardChanges'), 'attr') ?>"
    action="<?= esc(site_url('finance/'.$invoiceId.'/corrections/preview'), 'attr') ?>">
<?= csrf_field() ?><?= view('components/studio_context') ?>
<input type="hidden" name="idempotency_key" value="<?= bin2hex(random_bytes(24)) ?>">
<input type="hidden" name="amount_original" value="<?= esc($transferAmount, 'attr') ?>">
<input type="hidden" name="transfer_intent" value="1">
<label for="replacementPatient"><?= esc($tr('destination')) ?></label>
<?= view('finance/partials/destination_patient', ['isDraftOp'=>isset($transferDestination), 'panel'=>['destination'=>$transferDestination ?? null]]) ?>
<label for="ic-transfer-reason"><?= esc($tr('reason')) ?></label>
<textarea id="ic-transfer-reason" name="reason" dir="auto" required maxlength="2000" aria-describedby="ic-transfer-help"
    data-reason-choices="<?= esc(json_encode([$tr('wrongPatient')]), 'attr') ?>"
    data-required-message="<?= esc($tr('reasonRequired'), 'attr') ?>"><?= esc($transferDraft['reason'] ?? $tr('wrongPatient')) ?></textarea>
<p id="ic-transfer-help" class="ic-help"><?= esc($tr('transferReasonHelp')) ?></p>
<button class="ic-button" type="submit"><?= esc($tr('previewAction')) ?></button>
</form></details>
<?php endif ?>
<form class="ic-card ic-correction-compose" autocomplete="off" method="post" action="<?= esc(site_url('finance/' . $invoiceId . '/corrections/preview'), 'attr') ?>">
<?= csrf_field() ?><?= view('components/studio_context') ?><input type="hidden" name="idempotency_key" value="<?= esc($idempotencyKey, 'attr') ?>">
<?php if (!empty($canPrice)): ?>
    <h2><?= esc($tr('editPrice')) ?></h2>
    <input type="hidden" name="reviewed_total" value="<?= esc($position['corrected_charge'],'attr') ?>">
    <?php
    $previousLine = $requested ? $requestedCharge : old('price_line', '');
    $staleLine = $invalidRequest || !is_string($previousLine)
        || ($previousLine !== '' && $previousLine !== 'invoice' && !isset($priceLines[$previousLine]))
        || ($affectedCharges && $previousLine === '');
    if (!empty($priceLines) || $staleLine || $affectedCharges): ?>
    <label for="ic-line"><?= esc($tr('priceTarget')) ?></label>
    <select id="ic-line" name="price_line" required>
        <?php if ($staleLine): ?><option value="" selected disabled><?= esc($tr('reviewTarget')) ?></option><?php endif ?>
        <option value="invoice"><?= esc($tr('invoice').' · '.$position['corrected_charge'].' '.$bookedUnit) ?></option>
        <?php foreach ($priceLines ?? [] as $key=>$line): ?>
            <option value="<?= esc($key) ?>" <?= !$staleLine && $previousLine === $key ? 'selected' : '' ?>><?= esc($line['name'].' · '.$line['price'].' '.$bookedUnit) ?></option>
        <?php endforeach ?>
    </select>
    <?php if ((float)($invoice['discount_amount'] ?? 0) > 0): ?>
        <p class="ic-help"><?= esc($tr('keptDiscount')) ?> <bdi dir="ltr"><?= esc($invoice['discount_amount'].' '.$bookedUnit) ?></bdi></p>
    <?php endif ?>
    <?php endif ?>
    <label for="ic-amount"><?= esc($tr(empty($priceLines) ? 'newTotal' : 'newPrice')) ?> <bdi><?= esc($invoice['currency']) ?></bdi></label>
    <input id="ic-amount" name="new_total" inputmode="decimal" maxlength="14" dir="ltr" required
        value="<?= esc($staleLine ? '' : old('new_total', ''), 'attr') ?>" aria-describedby="ic-price-help">
    <p class="ic-help" id="ic-price-help"><?= esc($tr(empty($priceLines) ? 'lowerTotal' : 'priceHelp')) ?></p>
<?php else: ?>
<h2><?= esc($tr('preview')) ?></h2>
<label for="ic-amount"><?= esc($tr('amount')) ?></label>
<input id="ic-amount" name="amount_original" type="text" inputmode="decimal" pattern="[0-9]+([.][0-9]{1,2})?" maxlength="20" value="<?= esc(old('amount_original', ''), 'attr') ?>" dir="ltr" required>
<?php endif ?>
<label for="ic-reason"><?= esc($tr('reason')) ?></label>
<textarea id="ic-reason" data-reason-choices="<?= esc(json_encode([$tr('priceError'), $tr('serviceCancelled')]), 'attr') ?>"
                data-required-message="<?= esc($tr('reasonRequired'), 'attr') ?>" name="reason" minlength="3" maxlength="2000" aria-describedby="ic-reason-help" required><?= esc(old('reason', '')) ?></textarea>
<p id="ic-reason-help" class="ic-help"><?= esc($tr('reasonHelp')) ?></p>
<div class="ic-actions"><button class="ic-button" type="submit"><?= esc($tr('previewAction')) ?></button></div>
</form>
<?php endif ?>
<?php if ($corrections): ?><section id="issued-history" tabindex="-1" class="ic-card ic-issued-history"><h2><?= esc($tr('history')) ?></h2>
<div class="ic-scroll" role="region" tabindex="0" aria-label="<?= esc($tr('history'),'attr') ?>"><table class="ic-table" data-studio-grid data-grid-widths="28,22,28,22"><thead><tr><th><?= esc($tr('number')) ?></th><th><?= esc($tr('amountLabel')) ?></th><th><?= esc($tr('date')) ?></th><th><?= esc($tr('document')) ?></th></tr></thead><tbody>
<?php foreach ($corrections as $correction): ?><tr class="ic-record-row" data-href="<?= esc(site_url('finance/corrections/'.(int)$correction['id']),'attr') ?>"><td><bdi><?= esc($correction['document_number']) ?></bdi></td><td><bdi><?= esc($tr($correction['document_mode'] === 'operational_debit' ? 'increase' : 'reduction')) ?> <?= esc(ltrim($correction['amount_original'], '-')) ?> <?= esc($correction['currency']) ?></bdi></td><td><bdi><?= esc($correction['issued_at']) ?></bdi></td><td><a href="<?= esc(site_url('finance/corrections/' . (int) $correction['id']), 'attr') ?>"><?= esc($tr('view')) ?></a></td></tr><?php endforeach ?>
</tbody></table></div>
</section><?php endif ?>
<?php if (!empty($incompleteTargets)): ?>
<p class="ic-note ic-warning ic-noprint"><?= esc($tr('incompleteTargets')) ?></p>
<?php endif ?>
<?php if (!empty($creditUnavailable)): ?>
<p class="ic-note ic-warning"><?= esc($tr('creditUnavailable')) ?></p>
<?php elseif ($canWrite && isset($targets)): ?>
<details id="ic-links"><summary><?= esc($tr('replacement')) ?></summary>
<?php require __DIR__.'/link_replacement.php' ?>
</details><?php endif ?>

</div>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<?php if (!empty($transferAmount)): ?><script src="<?= base_url('assets/js/studio-patient-picker.js') ?>?v=<?= asset_version('assets/js/studio-patient-picker.js') ?>" defer></script><?php endif ?>
<script src="<?= base_url('assets/js/studio-corrections.js') ?>?v=<?= esc(asset_version('assets/js/studio-corrections.js')) ?>" defer></script><?= $this->endSection() ?>
