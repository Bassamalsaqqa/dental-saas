<?php helper('asset'); ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-corrections.css') ?>?v=<?= esc(asset_version('assets/css/studio-corrections.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$tr = static fn(string $key) => lang('InvoiceCorrections.' . $key);
$correction = $document['correction'];
$invoiceId = (int) $correction['finance_id'];
$correctionId = (int) $correction['id'];
$error = isset($retry) ? $tr('creditRetry') : session()->getFlashdata('correction_error');
$draft = $retry['draft'] ?? [];
$success = session()->getFlashdata('correction_success');
?>
<div class="ic-wrap ic-document"<?php if (isset($languageRetry)): ?> data-transfer-retry="<?= esc($languageRetry, 'attr') ?>"<?php endif ?> dir="<?= service('request')->getLocale() === 'ar' ? 'rtl' : 'ltr' ?>">
    <header class="ic-heading">
        <h1><?= esc($tr('document')) ?></h1>
        <div class="ic-actions ic-noprint">
            <?php if (!empty($document['snapshot']['replacement_finance_id'])): ?>
                <a class="button primary" href="<?= esc(site_url('finance/'.(int)$document['snapshot']['replacement_finance_id']), 'attr') ?>"><?= esc($tr('replacement')) ?></a>
            <?php endif ?>
            <a class="button secondary" href="<?= esc(site_url('finance/' . $invoiceId . '/corrections'), 'attr') ?>"><?= esc($tr('returnCorrections')) ?></a>
            <a class="button secondary" href="<?= esc(site_url('finance/' . $invoiceId), 'attr') ?>"><?= esc($tr('back')) ?></a>
        </div>
    </header>
    <p class="ic-note ic-warning"><?= esc($tr('operationalNotice')) ?></p>
    <?php if ($error): ?><p class="ic-note ic-error ic-noprint" role="alert"><?= esc($error) ?></p><?php endif ?>
    <?php if ($success): ?><p class="ic-note ic-noprint" role="status"><?= esc($success) ?></p><?php endif ?>

    <?php
    $issued = $document['snapshot']['position_after'] ?? [];
    $unit = $document['snapshot']['booked_unit'] ?? null;
    $metrics = ['newTotal'=>'corrected_charge', 'remaining'=>'outstanding', 'patientCredit'=>'patient_credit'];
    $current = array_intersect_key($document['position'] ?? [], array_flip($metrics));
    $changed = $unit && $issued ? array_diff_assoc($current, $issued) : [];
    ?>
    <?php if ($changed): ?>
        <section class="ic-card ic-noprint">
            <h2><?= esc($tr('invoiceNow')) ?></h2>
            <dl class="ic-grid">
                <?php foreach ($metrics as $label=>$key): if (!isset($changed[$key])) continue; ?>
                    <div><dt><?= esc($tr($label)) ?></dt><dd><bdi dir="ltr"><?= esc($changed[$key].' '.$unit) ?></bdi></dd></div>
                <?php endforeach ?>
            </dl>
        </section>
    <?php endif ?>
    <?php if (!empty($incompleteTargets)): ?>
        <p class="ic-note ic-warning ic-noprint"><?= esc($tr('incompleteTargets')) ?></p>
    <?php endif ?>
    <?php if (!empty($creditUnavailable)): ?>
        <p class="ic-note ic-error ic-noprint" role="alert"><?= esc($tr('creditUnavailable')) ?></p>
    <?php elseif ($canWrite && !empty($canApply) && !empty($document['source_hash']) && !empty($linkedTargets)): ?>
        <form class="ic-card ic-noprint" method="post" aria-labelledby="ic-allocation"
              action="<?= esc(site_url('finance/corrections/' . $correctionId . '/allocate'), 'attr') ?>">
            <?= csrf_field() ?><?= view('components/studio_context') ?>
            <input type="hidden" name="source_hash" value="<?= esc($document['source_hash'], 'attr') ?>">
            <input type="hidden" name="idempotency_key" value="<?= esc($idempotencyKey, 'attr') ?>">
            <h2 id="ic-allocation"><?= esc($tr('allocation')) ?></h2>
            <p><?= esc($tr('creditLimit')) ?> <bdi dir="ltr"><?= esc($creditLimit) ?></bdi></p>
            <p class="ic-help"><?= esc($tr('allocationHelp')) ?></p>
            <div class="ic-allocation-fields">
                <div>
                    <?php $targets = $linkedTargets; require __DIR__.'/replacement_picker.php' ?>
                </div>
                <div>
                    <label for="ic-apply-amount"><?= esc($tr('applyAmount').' '.$correction['currency']) ?></label>
                    <input id="ic-apply-amount" value="<?= esc($draft['amount_original'] ?? $suggestedAmount ?? '', 'attr') ?>" name="amount_original" type="text" dir="ltr" inputmode="decimal" pattern="[0-9٠-٩۰-۹]+([.٫][0-9٠-٩۰-۹]{1,2})?" maxlength="20" required>
                </div>
            </div>
            <label class="ic-check"><input type="checkbox" name="confirm" value="1" required><span><?= esc($tr('allocateConfirm')) ?></span></label>
            <button class="button primary" type="submit"><?= esc($tr('allocateAction')) ?></button>
        </form>
    <?php elseif ($canWrite && !empty($canApply) && !empty($document['source_hash'])): ?>
        <section class="ic-noprint">
            <?php $invoice = $document['position']['original']; $resumeCredit = $correctionId; require __DIR__.'/link_replacement.php' ?>
        </section>
    <?php endif ?>
    <section class="ic-card">
        <h2><?= esc($tr('atIssue')) ?></h2>
        <dl class="ic-grid">
            <?php if ($unit && $issued): ?>
                <?php foreach ($metrics as $label=>$key): ?>
                    <div><dt><?= esc($tr($label)) ?></dt><dd><bdi dir="ltr"><?= esc($issued[$key].' '.$unit) ?></bdi></dd></div>
                <?php endforeach ?>
            <?php endif ?>
            <?php if ($unit && ($line = $document['snapshot']['line_price'] ?? null)): ?>
                <div><dt><?= esc($line['name']) ?></dt><dd><bdi dir="ltr"><?= esc($line['before'].' → '.$line['after'].' '.$unit) ?></bdi></dd></div>
            <?php endif ?>
            <div><dt><?= esc($tr($correction['document_mode'] === 'operational_debit' ? 'increase' : 'reduction')) ?></dt><dd><bdi dir="ltr"><?= esc(ltrim($correction['amount_original'], '-').' '.$correction['currency']) ?></bdi></dd></div>
            <div><dt><?= esc($tr('invoice')) ?></dt><dd><bdi><?= esc($document['invoice']['transaction_id'] ?? $invoiceId) ?></bdi></dd></div>
            <div><dt><?= esc($tr('number')) ?></dt><dd><bdi><?= esc($correction['document_number']) ?></bdi></dd></div>
        </dl>
        <p class="ic-reason"><?= esc($tr('reason')) ?> · <bdi><?= esc($correction['reason']) ?></bdi></p>
        <p class="ic-help"><?= esc($tr('date')) ?> <bdi><?= esc($correction['issued_at']) ?></bdi> · <?= esc($tr('actor')) ?> <bdi><?= esc($correction['created_by']) ?></bdi> · <?= esc($tr('audit')) ?> <bdi><?= esc($correctionId) ?></bdi></p>
    </section>
    <details class="ic-noprint"><summary><?= esc($tr('noEdit')) ?></summary><p><?= esc($tr('preservation')) ?></p></details>

    <?php if ($document['applications']): ?>
    <section class="ic-card ic-applications" aria-labelledby="ic-applications">
        <h2 id="ic-applications"><?= esc($tr('applications')) ?> <bdi>(<?= count($document['applications']) ?>)</bdi></h2>
        <?php foreach ($document['applications'] as $application): ?>
            <?php $applicationId = (int) $application['id']; ?>
            <div class="ic-application">
                <dl class="ic-grid" id="ic-application-<?= $applicationId ?>">
                    <div><dt><?= esc($tr('target')) ?></dt><dd><bdi><?= esc(trim((string)($references[$application['target_finance_id']] ?? '')) ?: $tr('unknownInvoice')) ?></bdi></dd></div>
                    <div><dt><?= esc($tr('amountLabel')) ?></dt><dd><bdi><?= esc($application['amount_original']) ?> <?= esc($application['currency']) ?></bdi></dd></div>
                    <div><dt><?= esc($tr('date')) ?></dt><dd><bdi><?= esc($application['created_at']) ?></bdi></dd></div>
                </dl>
                <?php foreach (($application['return_history'] ?? []) as $returned): ?>
                    <p class="ic-reason"><?= esc($tr('returned')) ?> <bdi><?= esc($returned['created_at']) ?></bdi>: <bdi><?= esc($returned['reason']) ?></bdi></p>
                <?php endforeach ?>
                <?php if ($canWrite && empty($application['return_history'])): ?>
                    <?php $restore = ($retry['application'] ?? null) === $applicationId; ?>
                    <details class="ic-noprint" <?= $restore ? 'open' : '' ?>>
                    <summary id="ic-return-<?= $applicationId ?>"><?= esc($tr('returnApplication')) ?></summary>
                    <form class="ic-noprint" method="post" aria-labelledby="ic-return-<?= $applicationId ?>" aria-describedby="ic-application-<?= $applicationId ?>"
                          action="<?= esc(site_url('finance/corrections/' . $correctionId . '/applications/' . $applicationId . '/return'), 'attr') ?>">
                        <?= csrf_field() ?><?= view('components/studio_context') ?>
                        <input type="hidden" name="idempotency_key" value="<?= esc(bin2hex(random_bytes(24)), 'attr') ?>">
                        <label for="ic-return-reason-<?= $applicationId ?>"><?= esc($tr('returnReason')) ?></label>
                        <textarea id="ic-return-reason-<?= $applicationId ?>" data-reason-choices="<?= esc(json_encode([$tr('wrongInvoice'), $tr('duplicateCredit')]), 'attr') ?>"
                            data-required-message="<?= esc($tr('returnReasonRequired'), 'attr') ?>" name="reason" maxlength="2000" required><?= esc($restore ? ($draft['reason'] ?? '') : '') ?></textarea>
                        <label class="ic-check"><input type="checkbox" name="confirm" value="1" required><span><?= esc($tr('returnConfirm')) ?></span></label>
                        <button class="button primary" type="submit"><?= esc($tr('returnApplication')) ?></button>
                    </form>
                    </details>
                <?php endif ?>
            </div>
        <?php endforeach ?>
    </section>
    <?php endif ?>

    <div class="ic-noprint">
        <p class="ic-help"><?= esc($tr('printHelp')) ?></p>
        <p class="ic-help"><?= esc($tr('separateRefund')) ?></p>
    </div>
</div>
<?= $this->endSection() ?>
<?php if (isset($languageRetry)): ?><?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/studio-corrections.js') ?>?v=<?= esc(asset_version('assets/js/studio-corrections.js')) ?>" defer></script><?= $this->endSection() ?>
<?php endif ?>
