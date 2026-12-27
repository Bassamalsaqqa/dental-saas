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
$error = session()->getFlashdata('correction_error');
$success = session()->getFlashdata('correction_success');
?>
<div class="ic-wrap ic-document" dir="<?= service('request')->getLocale() === 'ar' ? 'rtl' : 'ltr' ?>">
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

    <section class="ic-card">
        <dl class="ic-grid">
        <?php if (isset($document['snapshot']['booked_unit']) && ($line = $document['snapshot']['line_price'] ?? null)): ?>
            <div><dt><?= esc($line['name']) ?></dt><dd><bdi dir="ltr"><?= esc($line['before'].' → '.$line['after'].' '.$document['snapshot']['booked_unit']) ?></bdi></dd></div>
        <?php endif ?>
            <?php if (isset($document['snapshot']['position_after'], $document['snapshot']['booked_unit'])): ?>
                <?php foreach (['newTotal'=>'corrected_charge', 'remaining'=>'outstanding', 'patientCredit'=>'patient_credit'] as $label=>$key): ?>
                    <div><dt><?= esc($tr($label)) ?></dt><dd><bdi dir="ltr"><?= esc($document['snapshot']['position_after'][$key].' '.$document['snapshot']['booked_unit']) ?></bdi></dd></div>
                <?php endforeach ?>
            <?php endif ?>
            <div><dt><?= esc($tr($correction['document_mode'] === 'operational_debit' ? 'increase' : 'reduction')) ?></dt><dd><bdi dir="ltr"><?= esc(ltrim($correction['amount_original'], '-').' '.$correction['currency']) ?></bdi></dd></div>
            <div><dt><?= esc($tr('invoice')) ?></dt><dd><bdi><?= esc($document['invoice']['transaction_id'] ?? $invoiceId) ?></bdi></dd></div>
            <div><dt><?= esc($tr('number')) ?></dt><dd><bdi><?= esc($correction['document_number']) ?></bdi></dd></div>
        </dl>
        <p class="ic-reason"><?= esc($tr('reason')) ?> · <bdi><?= esc($correction['reason']) ?></bdi></p>
        <p class="ic-help"><?= esc($tr('date')) ?> <bdi><?= esc($correction['issued_at']) ?></bdi> · <?= esc($tr('actor')) ?> <bdi><?= esc($correction['created_by']) ?></bdi> · <?= esc($tr('audit')) ?> <bdi><?= esc($correctionId) ?></bdi></p>
    </section>
    <details class="ic-noprint"><summary><?= esc($tr('noEdit')) ?></summary><p><?= esc($tr('preservation')) ?></p></details>

    <section class="ic-card ic-applications" aria-labelledby="ic-applications">
        <h2 id="ic-applications"><?= esc($tr('applications')) ?> <bdi>(<?= count($document['applications']) ?>)</bdi></h2>
        <?php foreach ($document['applications'] as $application): ?>
            <?php $applicationId = (int) $application['id']; ?>
            <div class="ic-application">
                <dl class="ic-grid" id="ic-application-<?= $applicationId ?>">
                    <div><dt><?= esc($tr('target')) ?></dt><dd><bdi><?= esc($application['target_finance_id']) ?></bdi></dd></div>
                    <div><dt><?= esc($tr('amountLabel')) ?></dt><dd><bdi><?= esc($application['amount_original']) ?> <?= esc($application['currency']) ?></bdi></dd></div>
                    <div><dt><?= esc($tr('date')) ?></dt><dd><bdi><?= esc($application['created_at']) ?></bdi></dd></div>
                </dl>
                <?php foreach (($application['return_history'] ?? []) as $returned): ?>
                    <p class="ic-reason"><?= esc($tr('returned')) ?> <bdi><?= esc($returned['created_at']) ?></bdi>: <bdi><?= esc($returned['reason']) ?></bdi></p>
                <?php endforeach ?>
                <?php if ($canWrite && empty($application['return_history'])): ?>
                    <form class="ic-noprint" method="post" aria-labelledby="ic-return-<?= $applicationId ?>" aria-describedby="ic-application-<?= $applicationId ?>"
                          action="<?= esc(site_url('finance/corrections/' . $correctionId . '/applications/' . $applicationId . '/return'), 'attr') ?>">
                        <?= csrf_field() ?><?= view('components/studio_context') ?>
                        <input type="hidden" name="idempotency_key" value="<?= esc(bin2hex(random_bytes(24)), 'attr') ?>">
                        <h3 id="ic-return-<?= $applicationId ?>"><?= esc($tr('returnApplication')) ?> <bdi>#<?= esc($application['id']) ?></bdi></h3>
                        <label for="ic-return-reason-<?= $applicationId ?>"><?= esc($tr('returnReason')) ?></label>
                        <textarea id="ic-return-reason-<?= $applicationId ?>" data-reason-choices="<?= esc(json_encode([$tr('wrongInvoice'), $tr('duplicateCredit')]), 'attr') ?>"
                            data-required-message="<?= esc($tr('returnReasonRequired'), 'attr') ?>" name="reason" maxlength="2000" required></textarea>
                        <label class="ic-check"><input type="checkbox" name="confirm" value="1" required><span><?= esc($tr('returnConfirm')) ?></span></label>
                        <button class="button primary" type="submit"><?= esc($tr('returnApplication')) ?></button>
                    </form>
                <?php endif ?>
            </div>
        <?php endforeach ?>
    </section>

    <?php if ($canWrite && $correction['document_mode'] !== 'operational_debit' && !empty($document['source_hash'])): ?>
        <form class="ic-card ic-noprint" method="post" aria-labelledby="ic-allocation"
              action="<?= esc(site_url('finance/corrections/' . $correctionId . '/allocate'), 'attr') ?>">
            <?= csrf_field() ?><?= view('components/studio_context') ?>
            <input type="hidden" name="source_hash" value="<?= esc($document['source_hash'], 'attr') ?>">
            <input type="hidden" name="idempotency_key" value="<?= esc($idempotencyKey, 'attr') ?>">
            <h2 id="ic-allocation"><?= esc($tr('allocation')) ?></h2>
            <p class="ic-help"><?= esc($tr('allocationHelp')) ?></p>
            <div class="ic-allocation-fields">
                <div>
                    <label for="ic-target"><?= esc($tr('replacementId')) ?></label>
                    <input id="ic-target" type="text" name="target_finance_id" dir="ltr" inputmode="numeric" pattern="[0-9]+" maxlength="18" required>
                </div>
                <div>
                    <label for="ic-apply-amount"><?= esc($tr('amount')) ?></label>
                    <input id="ic-apply-amount" name="amount_original" type="text" dir="ltr" inputmode="decimal" pattern="[0-9]+([.][0-9]{1,2})?" maxlength="20" required>
                </div>
            </div>
            <label class="ic-check"><input type="checkbox" name="confirm" value="1" required><span><?= esc($tr('allocateConfirm')) ?></span></label>
            <button class="button primary" type="submit"><?= esc($tr('allocateAction')) ?></button>
        </form>
    <?php endif ?>
    <div class="ic-noprint">
        <p class="ic-help"><?= esc($tr('printHelp')) ?></p>
        <p class="ic-help"><?= esc($tr('separateRefund')) ?></p>
    </div>
</div>
<?= $this->endSection() ?>
