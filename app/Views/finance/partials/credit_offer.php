<?php
// A finance-only operator can see the balance, but cannot open a patient review.
$target = $offer['target'] ?? $offer['targets'][0];
$query = http_build_query(['invoice'=>$target, 'return_to'=>$offer['return'] ?? null]);
$href = site_url('patient/'.$offer['patient'].'/credit').($query ? '?'.$query : '');
?>
<?php if ($offer['canApply']): ?>
    <?php if (!empty($offer['modal'])): ?>
        <button type="button" class="button secondary" data-credit-review="<?= esc($href, 'attr') ?>">
    <?php else: ?>
        <a class="button primary" <?= !empty($offer['return']) ? 'data-ledger-action="'.(isset($offer['target']) ? 'apply-credit' : 'credit').'"' : '' ?>
           <?php if (!empty($offer['describeInvoice'])): ?>aria-describedby="receive-patient receive-invoice-<?= (int)$target ?>"<?php endif ?>
           data-credit-offer href="<?= esc($href, 'attr') ?>"
           <?= !empty($offer['quick']) ? 'data-quick-payment' : '' ?>
           <?= !empty($offer['focus']) ? 'autofocus' : '' ?>>
    <?php endif ?>
        <?= esc(lang('ReceiptLink.applyCredit')) ?>
        <?php if ($offer['available'] !== null): ?><bdi dir="ltr"><?= esc($offer['available'].' '.$offer['unit']) ?></bdi><?php endif ?>
    <?php if (!empty($offer['modal'])): ?></button><?php else: ?></a><?php endif ?>
<?php else: ?>
    <span data-credit-offer tabindex="-1"><?= esc(lang('ReceiptLink.availableCredit')) ?>
        <bdi dir="ltr"><?= esc($offer['available'] === null ? lang('Finance.providerCurrencyUnavailable') : $offer['available'].' '.$offer['unit']) ?></bdi>
        · <?= esc(lang('ReceiptLink.creditAccess')) ?></span>
<?php endif ?>
