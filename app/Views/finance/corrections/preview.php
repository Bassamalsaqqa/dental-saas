<?php helper('asset'); ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-corrections.css') ?>?v=<?= esc(asset_version('assets/css/studio-corrections.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$tr = static fn(string $key) => lang('InvoiceCorrections.' . $key);
$invoice = $preview['invoice']; $invoiceId = (int) $invoice['id'];
$requiresApproval = !empty($preview['requires_manager_approval']);
$hasApproval = !empty($payload['approval_id']);
?>

<div class="ic-wrap" data-correction-return="<?= esc(site_url('finance/'.$invoiceId.'/corrections'), 'attr') ?>" dir="<?= service('request')->getLocale() === 'ar' ? 'rtl' : 'ltr' ?>">
<?php if (empty($preview['transfer'])): ?>
<header class="ic-heading"><h1><?= esc($tr('preview')) ?></h1><a class="button secondary" href="<?= esc(site_url('finance/'.$invoiceId.'/corrections'),'attr') ?>"><?= esc($tr('returnCorrections')) ?></a></header><div class="ic-note ic-warning"><?= esc($tr('operationalNotice')) ?></div>
<?php endif ?>
<?php if (!empty($preview['source_review']['direct']) || !empty($preview['source_review']['charges'])): ?>
    <p class="ic-note ic-warning"><?= esc(lang('Finance.clinicalDebtReview')) ?>
        <?php foreach ($preview['source_review']['charges'] as $id): ?>
            <?= esc(lang('Finance.affectedCharge')) ?> <bdi dir="ltr">#<?= (int)$id ?></bdi>
        <?php endforeach ?>
    </p>
<?php endif ?>
<section class="ic-card">
    <?php if (!empty($preview['transfer'])): ?>
    <h1><?= esc($tr('move')) ?></h1>
    <p><?= esc($tr('reason')) ?> · <bdi><?= esc($payload['reason']) ?></bdi></p>
    <dl class="ic-grid">
        <div><dt><?= esc($tr('from')) ?></dt><dd><bdi><?= esc($preview['transfer']['from']) ?></bdi></dd></div>
        <div><dt><?= esc($tr('destination')) ?></dt><dd><bdi><?= esc($preview['transfer']['to']) ?></bdi></dd></div>
        <div><dt><?= esc($tr('newDebt')) ?></dt><dd><bdi dir="ltr"><?= esc($payload['amount_original'].' '.$invoice['currency']) ?></bdi></dd></div>
        <?php if ($preview['projected_position']['patient_credit_cents']): ?>
        <div><dt><?= esc($tr('retainedCredit')) ?></dt><dd><bdi dir="ltr"><?= esc($preview['projected_position']['patient_credit'].' '.$preview['booked_unit']) ?></bdi></dd></div>
        <?php endif ?>
    </dl>
    <?php else: ?>
    <p><?= esc($tr('invoice')) ?> <bdi><?= esc($invoice['transaction_id'] ?? $invoiceId) ?></bdi> · <?= esc($payload['reason']) ?></p>
    <dl class="ic-grid">
        <?php if ($line = $preview['line_price'] ?? null): ?>
            <div><dt><?= esc($line['name']) ?></dt><dd><bdi dir="ltr"><?= esc($line['before'].' → '.$line['after'].' '.$preview['booked_unit']) ?></bdi></dd></div>
        <?php endif ?>
        <div><dt><?= esc($tr('currentPrice')) ?></dt><dd><bdi dir="ltr"><?= esc($preview['position']['corrected_charge'].' '.$preview['booked_unit']) ?></bdi></dd></div>
        <div><dt><?= esc($tr(!empty($payload['increase']) ? 'increase' : 'reduction')) ?></dt><dd><bdi dir="ltr"><?= esc($payload['amount_original'].' '.$invoice['currency']) ?></bdi></dd></div>
        <?php foreach (['newTotal'=>'corrected_charge','settled'=>'effective_settlement','remaining'=>'outstanding','patientCredit'=>'patient_credit'] as $label=>$key): ?>
            <div><dt><?= esc($tr($label)) ?></dt><dd><bdi dir="ltr"><?= esc($preview['projected_position'][$key].' '.$preview['booked_unit']) ?></bdi></dd></div>
        <?php endforeach ?>
    </dl>
    <?php endif ?>
</section>
<?php if ($requiresApproval): ?>
<section class="ic-card"><h2><?= esc($tr('providerTitle')) ?></h2><p class="ic-help"><?= esc($tr('providerNotice')) ?></p>
<?php if (!empty($preview['provider_impact'])): ?><div class="ic-scroll" role="region" tabindex="0" aria-label="<?= esc($tr('providerTitle'),'attr') ?>"><table class="ic-table" data-studio-grid data-grid-widths="28,28,28,16"><thead><tr><th><?= esc($tr('providerGross')) ?></th><th><?= esc($tr('providerShare')) ?></th><th><?= esc($tr('providerPaid')) ?></th><th><?= esc($tr('currency')) ?></th></tr></thead><tbody>
<?php foreach (($preview['provider_impact']['allocations'] ?? []) as $impact): if (!is_array($impact)) { continue; } ?>
<tr><td><bdi><?= esc($impact['gross_amount'] ?? $impact['gross'] ?? '') ?></bdi></td><td><bdi><?= esc($impact['provider_share_amount'] ?? $impact['provider_share'] ?? '') ?></bdi>
<?php if (isset($impact['revised_share'])): ?>
    <p><?= esc(lang('Finance.afterCorrection',[$impact['revised_share']])) ?></p>
    <?php if ((float)$impact['overpayment'] > 0): ?>
        <strong><?= esc(lang('Finance.overpayment',[$impact['overpayment'],$impact['currency']])) ?></strong>
    <?php endif ?>
<?php endif ?></td><td><bdi><?= esc($impact['provider_paid_amount'] ?? $impact['paid_amount'] ?? '') ?></bdi></td><td><bdi><?= esc($impact['currency'] ?? '') ?></bdi></td></tr>
<?php endforeach ?></tbody></table></div><?php endif ?>
<p class="ic-note ic-warning"><?= esc($tr($hasApproval ? 'approvalGranted' : 'approvalRequired')) ?></p>
</section><?php endif ?>
<?php $isApproval = $requiresApproval && !$hasApproval; if (!$isApproval || $canApprove): ?>
<form class="ic-card" autocomplete="off" method="post" action="<?= esc(site_url('finance/' . $invoiceId . '/corrections/' . ($isApproval ? 'approve' : 'issue')), 'attr') ?>">
<?= csrf_field() ?><?= view('components/studio_context') ?>
<?php if (!empty($payload['price_line'])): ?><input type="hidden" name="price_line" value="<?= esc($payload['price_line'], 'attr') ?>"><?php endif ?>
<?php if (!empty($payload['increase'])): ?><input type="hidden" name="increase" value="1"><?php endif ?>
<?php foreach (['amount_original','reason','idempotency_key'] as $field): ?><input type="hidden" name="<?= esc($field, 'attr') ?>" value="<?= esc($payload[$field], 'attr') ?>"><?php endforeach ?>
<?php if (!empty($preview['transfer'])): ?><input type="hidden" name="destination_patient" value="<?= (int)$payload['destination_patient'] ?>"><?php endif ?>
<input type="hidden" name="source_hash" value="<?= esc($preview['source_hash'], 'attr') ?>">
<?php if ($hasApproval): ?><input type="hidden" name="approval_id" value="<?= esc($payload['approval_id'], 'attr') ?>"><?php endif ?>
<?php if (!empty($preview['transfer'])): ?>
<div class="ic-actions">
<button class="ic-button" type="submit" name="confirm" value="1"><?= esc($tr('moveAction')) ?></button>
<a class="button secondary" href="<?= esc(site_url('finance/'.$invoiceId),'attr') ?>"><?= esc($tr('back')) ?></a>
</div>
<p class="ic-help"><?= esc($tr('operationalNotice')) ?></p>
<?php else: ?>
<label class="ic-check"><input type="checkbox" name="confirm" value="1" required><span><?= esc($tr($isApproval ? 'approveConfirm' : 'issueConfirm')) ?></span></label>
<button class="ic-button" type="submit"><?= esc($tr($isApproval ? 'approveAction' : 'issueAction')) ?></button>
<?php endif ?>
</form><?php endif ?>

</div>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-corrections.js') ?>?v=<?= esc(asset_version('assets/js/studio-corrections.js')) ?>" defer></script><?= $this->endSection() ?>
