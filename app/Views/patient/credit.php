<?php
use App\Services\InvoiceCorrectionMoney as Money;
use App\Services\ProviderCurrencySummary;

helper('asset');
$t = static fn(string $key): string => esc(lang('ReceiptLink.'.$key));
$money = static fn(int $cents): string => esc($cents <= Money::MAX_CENTS
    ? ProviderCurrencySummary::native(Money::decimal($cents), $unit) : lang('Finance.currentBalanceUnavailable'));
$path = 'patient/'.(int)$patient['id'].'/credit';
$back = site_url($return).'#account-credit';
$retry = !empty($retry);
$available ??= array_sum(array_column($sources, 'free'));
$limited ??= false;
$errors = !$retry && $sources && $invoices && in_array($message, ['invalidAmount', 'amountExceedsFree', 'amountExceedsDue'], true)
    ? \App\Services\ReceiptAllocation::creditFieldErrors($sources, $draft['amounts'], Money::nonNegative($invoices[$draft['invoice']]['due']))
    : [];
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
        <p class="form-notice" role="alert" tabindex="-1" <?= !$errors ? 'autofocus' : '' ?>><?= $t($message) ?></p>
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
    <form class="studio-form" method="post" action="<?= esc(site_url($path).'?'.http_build_query(['return_to'=>$return]), 'attr') ?>" data-unsaved-form>
        <?= csrf_field() ?>
        <?= view('components/studio_context') ?>
        <input type="hidden" name="rendered_clinic_id" value="<?= (int)$renderedClinicId ?>">
        <input type="hidden" name="key" value="<?= esc($key, 'attr') ?>">
        <div class="form-field">
            <label for="credit-invoice"><?= $t('target') ?></label>
            <select id="credit-invoice" name="invoice" required dir="ltr">
                <?php foreach ($invoices as $id=>$invoice): ?>
                    <?php if ($retry && (string)$id !== $draft['invoice']) continue ?>
                    <option value="<?= (int)$id ?>" <?= (string)$id === $draft['invoice'] ? 'selected' : '' ?>>
                        <?= esc($invoice['number'].' · '.$invoice['date'].' · '.$invoice['due'].' '.$unit) ?><?php if (!empty($invoice['source_review'])): ?> · <?= esc(lang('Finance.sourceReviewRequired')) ?><?php endif ?>
                    </option>
                <?php endforeach ?>
            </select>
        </div>
        <p><?= $t('availableCredit') ?> <strong><bdi dir="ltr"><?= $money($available) ?></bdi></strong></p>
        <?php if ($limited): ?><p class="form-notice"><?= $t('creditLimit') ?></p><?php endif ?>
        <?php if ($review): ?>
            <section aria-labelledby="credit-preview-title" data-credit-preview>
                <h2 id="credit-preview-title" tabindex="-1" <?= !empty($post) && !$message ? 'autofocus' : '' ?>><?= $t('creditProposal') ?> · <bdi dir="ltr"><?= $money($review['total']) ?></bdi></h2>
                <?php if (!empty($invoices[$draft['invoice']]['source_review'])): ?><p class="money-warning"><?= esc(lang('Finance.sourceReviewRequired')) ?></p><?php endif ?>
                <p><strong><?= $t('creditDue') ?> <bdi dir="ltr"><?= $money(Money::cents($review['change']['after'])) ?></bdi></strong></p>
                <p><strong><?= $t('creditLeft') ?> <bdi dir="ltr"><?= $money($available - $review['total']) ?></bdi></strong></p>
                <?php if (count($sources) > 1 && $available > $review['total']): ?>
                    <?php foreach (array_slice(array_intersect_key($sources, $review['sources']), 0, 3, true) as $id=>$source): ?>
                        <p><?= $t('receipt') ?> <bdi><?= esc($source['number']) ?></bdi>
                            · <?= $t('creditUsed') ?> <bdi dir="ltr"><?= $money($source['free'] - Money::cents($review['sources'][$id]['available_after'])) ?></bdi></p>
                    <?php endforeach ?>
                    <?php if (count($review['sources']) > 3): ?><p><?= $t('creditDistribution') ?> · <bdi><?= count($review['sources']) ?></bdi></p><?php endif ?>
                <?php endif ?>
                <p><?= $t('creditNet') ?></p>
            </section>
            <p hidden role="status" data-credit-changed><?= $t('creditChanged') ?></p>
        <?php endif ?>
        <?php if (count($sources) > 1): ?><p><?= $t('creditOrder') ?></p><?php endif ?>
        <details <?= !$review || $retry ? 'open' : '' ?>>
            <summary><?= $t('creditDistribution') ?></summary>
            <?php if (!$retry): ?><p><?= $t('creditChoose') ?></p><?php endif ?>
            <div class="form-grid">
                <?php foreach ($sources as $id=>$source): ?>
                    <div class="form-field">
                        <label for="credit-<?= (int)$id ?>"><?= $t('receipt') ?> <bdi><?= esc($source['number']) ?></bdi>
                            · <bdi dir="ltr"><?= esc($source['date']) ?></bdi>
                            · <?= $t('available') ?> <bdi dir="ltr"><?= $money($source['free']) ?></bdi>
                        </label>
                        <input type="text" dir="ltr" inputmode="decimal" maxlength="13" id="credit-<?= (int)$id ?>"
                               name="amounts[<?= (int)$id ?>]" value="<?= esc($draft['amounts'][$id], 'attr') ?>" <?= $retry ? 'readonly' : '' ?>
                               <?php if (isset($errors[$id])): ?>aria-invalid="true" aria-describedby="credit-error-<?= (int)$id ?>" <?= $id === array_key_first($errors) ? 'autofocus' : '' ?><?php endif ?>>
                        <?php if (isset($errors[$id])): ?>
                            <p class="form-notice" id="credit-error-<?= (int)$id ?>"><?= esc(lang('ReceiptLink.'.$errors[$id], [
                                'limit'=>"\u{2066}".ProviderCurrencySummary::native(Money::decimal($source['free']), $unit)."\u{2069}",
                            ])) ?></p>
                        <?php endif ?>
                    </div>
                <?php endforeach ?>
            </div>
        </details>
        <details <?= !$review || $retry || $draft['note'] !== '' ? 'open' : '' ?>>
            <summary><?= $t('creditDetails') ?></summary>
            <div class="form-grid">
                <?php foreach (['reason'=>'creditWhy', 'note'=>'noteOptional'] as $field=>$label): ?>
                    <div class="form-field">
                        <label for="credit-<?= $field ?>"><?= $t($label) ?></label>
                        <input dir="auto" id="credit-<?= $field ?>" name="<?= $field ?>" value="<?= esc($draft[$field], 'attr') ?>"
                               <?= $field === 'reason' ? 'required maxlength="240"' : 'maxlength="160"' ?> <?= $retry ? 'readonly' : '' ?>>
                    </div>
                <?php endforeach ?>
            </div>
        </details>
        <footer class="management-actions">
            <button class="button primary" type="submit" name="confirm" value="<?= $review ? '1' : '0' ?>"
                    data-review-label="<?= $t('creditReview') ?>"><?= $t($retry ? 'creditRetry' : ($review ? 'confirmCredit' : 'creditReview')) ?></button>
            <?php if (!$retry): ?>
                <button class="button secondary" type="submit" name="suggest" value="1" data-suggest <?= $review ? 'hidden' : '' ?>><?= $t('creditSuggest') ?></button>
            <?php endif ?>
            <a class="button secondary" href="<?= esc($back, 'attr') ?>"><?= $t('cancel') ?></a>
        </footer>
    </form>
    <?php else: ?>
        <a class="button secondary" href="<?= esc($back, 'attr') ?>"><?= $t('cancel') ?></a>
    <?php endif ?>
</section>
<script>
(() => {
    const invalid = document.querySelector('#credit-invoice')?.form?.querySelectorAll('[aria-invalid="true"]');
    invalid?.forEach(field => field.addEventListener('input', () => {
        document.getElementById(field.getAttribute('aria-describedby')).hidden = true;
        field.removeAttribute('aria-invalid');
        field.removeAttribute('aria-describedby');
    }, {once: true}));
    if (invalid?.length) {
        invalid[0].focus({preventScroll:true});
        invalid[0].closest('.form-field').scrollIntoView({block:'center'});
    }
    const preview = document.querySelector('[data-credit-preview]');
    if (!preview || preview.closest('form').querySelector('input[readonly]')) return;
    const form = preview.closest('form');
    const button = form.querySelector('[data-review-label]');
    form.addEventListener('input', () => {
        preview.hidden = true;
        form.querySelector('[data-credit-changed]').hidden = false;
        form.querySelector('[data-suggest]').hidden = false;
        button.value = '0';
        button.textContent = button.dataset.reviewLabel;
    }, {once: true});
})();
</script>
<?= $this->endSection() ?>
