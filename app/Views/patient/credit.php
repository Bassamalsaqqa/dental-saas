<?php
use App\Services\InvoiceCorrectionMoney as Money;
use App\Services\ProviderCurrencySummary;

helper('asset');
$t = static fn(string $key): string => esc(lang('ReceiptLink.'.$key));
$money = static fn(int $cents): string => esc(ProviderCurrencySummary::native(Money::decimal($cents), $unit));
$path = 'patient/'.(int)$patient['id'].'/credit';
$back = site_url($return).'#account-credit';
$retry = !empty($retry);
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<section class="form-section">
    <header>
        <h1><?= $t('applyCredit') ?></h1>
        <h2><bdi><?= esc(trim($patient['first_name'].' '.$patient['last_name'])) ?></bdi> · <bdi dir="ltr"><?= esc($patient['patient_id']) ?></bdi></h2>
        <p><?= $t('effect_apply') ?></p>
    </header>
    <?php if ($message): ?>
        <p class="form-notice" role="alert" tabindex="-1" autofocus><?= $t($message) ?></p>
    <?php endif ?>
        <?php if ($sources && $pages > 1 && !$retry): ?>
            <nav class="management-actions" aria-label="<?= $t('target') ?>">
                <?php foreach ([$page-1=>'previous', $page+1=>'next'] as $number=>$label): ?>
                    <?php if ($number >= 1 && $number <= $pages): ?>
                        <a class="button secondary" href="<?= esc(site_url($path).'?'.http_build_query(['page'=>$number, 'return_to'=>$return]), 'attr') ?>"><?= esc(lang('Studio.'.$label)) ?></a>
                    <?php endif ?>
                <?php endforeach ?>
            </nav>
        <?php endif ?>
    <?php if ($sources && $invoices): ?>
    <form class="studio-form" method="post" action="<?= esc(site_url($path), 'attr') ?>" data-unsaved-form>
        <?= csrf_field() ?>
        <?= view('components/studio_context') ?>
        <input type="hidden" name="rendered_clinic_id" value="<?= (int)$clinic ?>">
        <input type="hidden" name="key" value="<?= esc($key, 'attr') ?>">
        <div class="form-field">
            <label for="credit-invoice"><?= $t('target') ?></label>
            <select id="credit-invoice" name="invoice" required dir="ltr">
                <?php foreach ($invoices as $id=>$invoice): ?>
                    <?php if ($retry && (string)$id !== $draft['invoice']) continue ?>
                    <option value="<?= (int)$id ?>" <?= (string)$id === $draft['invoice'] ? 'selected' : '' ?>>
                        <?= esc($invoice['number'].' · '.$invoice['date'].' · '.$invoice['due'].' '.$unit) ?>
                    </option>
                <?php endforeach ?>
            </select>
        </div>
        <?php if ($message !== 'creditChoose'): ?><p><?= $t('creditChoose') ?></p><?php endif ?>
        <div class="form-grid">
            <?php foreach ($sources as $id=>$source): ?>
                <div class="form-field">
                    <label for="credit-<?= (int)$id ?>"><?= $t('receipt') ?> <bdi><?= esc($source['number']) ?></bdi>
                        · <bdi dir="ltr"><?= esc($source['date']) ?></bdi>
                        · <?= $t('available') ?> <bdi dir="ltr"><?= $money($source['free']) ?></bdi>
                    </label>
                    <input type="text" dir="ltr" inputmode="decimal" maxlength="13" id="credit-<?= (int)$id ?>"
                           name="amounts[<?= (int)$id ?>]" value="<?= esc($draft['amounts'][$id], 'attr') ?>" <?= $retry ? 'readonly' : '' ?>>
                </div>
            <?php endforeach ?>
            <?php foreach (['reason'=>'creditWhy', 'note'=>'noteOptional'] as $field=>$label): ?>
                <div class="form-field">
                    <label for="credit-<?= $field ?>"><?= $t($label) ?></label>
                    <input id="credit-<?= $field ?>" name="<?= $field ?>" value="<?= esc($draft[$field], 'attr') ?>"
                           <?= $field === 'reason' ? 'required maxlength="240"' : 'maxlength="160"' ?> <?= $retry ? 'readonly' : '' ?>>
                </div>
            <?php endforeach ?>
        </div>
        <?php if ($review): ?>
            <section class="form-section" data-credit-preview>
                <h2><?= $t('creditAfterTitle') ?> · <bdi dir="ltr"><?= $money($review['total']) ?></bdi></h2>
                <?php
                $balances = [lang('ReceiptLink.invoice').' '.$review['change']['number']=>Money::cents($review['change']['before'])];
                if ($net !== null && $available !== null) {
                    $balances[lang('Finance.invoiceOutstanding')] = $net + $available;
                    $balances[lang('Finance.unappliedMoney')] = $available;
                }
                foreach ($balances as $label=>$before): ?>
                    <p><bdi><?= esc($label) ?></bdi> · <?= $t('creditBefore') ?> <bdi dir="ltr"><?= $money($before) ?></bdi>
                        · <?= $t('creditAfterValue') ?> <bdi dir="ltr"><?= $money($before - $review['total']) ?></bdi></p>
                <?php endforeach ?>
                <?php if ($net !== null): ?>
                    <p><?= $t('creditNet') ?> · <?= esc(\App\Services\PatientLedgerActions::balanceLabel($net)) ?>
                        <bdi dir="ltr"><?= $money(abs($net)) ?></bdi></p>
                <?php endif ?>
            </section>
        <?php endif ?>
        <footer class="management-actions">
            <button class="button primary" type="submit" name="confirm" value="<?= $review ? '1' : '0' ?>"
                    data-review-label="<?= $t('creditReview') ?>"><?= $t($review ? 'confirm_apply' : 'creditReview') ?></button>
            <a class="button secondary" href="<?= esc($back, 'attr') ?>"><?= $t('cancel') ?></a>
        </footer>
    </form>
    <?php else: ?>
        <a class="button secondary" href="<?= esc($back, 'attr') ?>"><?= $t('cancel') ?></a>
    <?php endif ?>
</section>
<script>
(() => {
    const preview = document.querySelector('[data-credit-preview]');
    if (!preview) return;
    const form = preview.closest('form');
    const button = form.querySelector('[data-review-label]');
    form.addEventListener('input', () => {
        preview.hidden = true;
        button.value = '0';
        button.textContent = button.dataset.reviewLabel;
    }, {once: true});
})();
</script>
<?= $this->endSection() ?>
