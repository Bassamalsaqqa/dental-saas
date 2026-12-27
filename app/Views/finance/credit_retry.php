<?= $this->extend('layouts/studio') ?>
<?= $this->section('content') ?>
<h1><?= esc(lang('ReceiptLink.creditRetry')) ?></h1>
<p><bdi><?= esc(trim(($patient['first_name'] ?? '').' '.($patient['last_name'] ?? ''))) ?></bdi></p>
<p class="form-notice" role="alert"><?= esc(lang($scanMismatch ? 'ReceiptLink.creditScanMismatch' : 'ReceiptLink.creditUncertain')) ?></p>
<form method="post" action="<?= esc(site_url('finance/store'), 'attr') ?>" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <?= view('components/studio_context') ?>
    <input type="hidden" name="credit_retry" value="<?= esc($languageRetry, 'attr') ?>">
    <?php if ($reattach): ?>
        <label class="form-field"><?= esc(lang('Finance.reattachFile')) ?>
            <input type="file" name="check_scan" required>
        </label>
    <?php endif ?>
    <button type="submit" class="button primary"><?= esc(lang('ReceiptLink.creditRetry')) ?></button>
    <a class="button secondary" href="<?= esc(site_url('finance'), 'attr') ?>"><?= esc(lang('Studio.back')) ?></a>
</form>
<?= $this->endSection() ?>
