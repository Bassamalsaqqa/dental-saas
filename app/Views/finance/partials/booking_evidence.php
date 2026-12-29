<?php
$evidenceLabel = static fn(string $key): string => esc(lang('ReceiptLink.'.$key));
$entryLabel = static function (string $kind) use ($isExpense): string {
    if ($kind === 'document.expense') return esc(lang('Finance.expense'));
    if ($kind === 'document.invoice') return esc(lang('ReceiptLink.evidenceInvoice'));
    if ($kind === 'document.payment') return esc(lang('ReceiptLink.evidenceStandalone'));
    [, $label] = \App\Services\FinanceDocumentSummary::receipt(substr($kind, 8), $isExpense);
    return esc(lang('Finance.'.$label));
};
$decision = $bookingEvidence['decision'] ?? 'readOnly';
$reviewReference = trim((string)$finance['transaction_id']);
if ($reviewReference !== '' && $selectedReceipt) $reviewReference .= ' / #'.(int)$selectedReceiptId;
?>
<strong><?= $evidenceLabel('reviewEvidence') ?> · <bdi dir="ltr"><?= esc($reviewReference) ?></bdi></strong>
<p><?= $evidenceLabel($isPayment ? 'recordedUnknown' : 'groupUnknown') ?></p>
<?php if (!$isInvoice && !$isPayment && !$isExpense): ?>
    <p><?= $evidenceLabel('decision_readOnly') ?></p>
<?php elseif (empty($bookingEvidence['manager'])): ?>
    <p><?= $evidenceLabel('shareReference') ?></p>
    <?php if ($reviewReference !== ''): ?>
        <button type="button" class="button secondary" data-review-reference="<?= esc($reviewReference, 'attr') ?>"
                data-copied="<?= $evidenceLabel('referenceCopied') ?>" data-fallback="<?= $evidenceLabel('referenceManual') ?>" hidden>
            <?= $evidenceLabel('copyReference') ?>
        </button>
        <span role="status" data-reference-feedback></span>
    <?php endif ?>
<?php else: ?>
    <p><?= $evidenceLabel('decision_'.$decision) ?></p>
    <?php foreach ($bookingEvidence['rows'] ?? [] as $proof): ?>
        <details>
            <summary>
                <?= $entryLabel($proof['kind']) ?>
                <bdi dir="ltr">#<?= (int)$proof['id'] ?> · <?= esc($proof['effective_day'] ?? '—') ?></bdi>
                <?= $evidenceLabel('status_'.$proof['status']) ?>
                <?php if ($proof['unit'] && isset($proof['amount_cents'])): ?>
                    <bdi dir="ltr"><?= esc(\App\Services\InvoiceCorrectionMoney::decimal($proof['amount_cents'])) ?> <?= esc($proof['unit']) ?></bdi>
                <?php endif ?>
                <bdi dir="ltr"><?= esc(implode(' / ', $proof['evidence_units']) ?: ($proof['unit'] ?? '—')) ?></bdi>
            </summary>
            <p><?= $evidenceLabel('evidenceBooked') ?> <bdi dir="ltr"><?= esc($proof['booking_day'] ?? '—') ?></bdi></p>
            <p><?= esc(lang('Finance.originalAmount')) ?> <bdi dir="ltr"><?= esc($proof['amount_original'] ?? '—') ?> <?= esc($proof['currency'] ?? '') ?></bdi>
                · <?= esc(lang('Finance.recordedRate')) ?> <bdi dir="ltr"><?= esc($proof['exchange_rate'] ?? '—') ?></bdi></p>
            <p><?= $evidenceLabel('source_'.$proof['evidence']) ?> <bdi><?= esc(implode(', ', $proof['sources'])) ?></bdi></p>
        </details>
    <?php endforeach ?>
    <?php if ($decision === 'inferable'): ?>
        <p><?= $evidenceLabel('evidenceEffect') ?></p>
        <?php foreach ($bookingEvidence['totals_cents'] as $kind=>$amounts):
            if (!isset($amounts['inferable']['ILS'])) continue;
            $before = $amounts['verified']['ILS'] ?? null;
            $after = \App\Services\InvoiceCorrectionMoney::sum($before ?? 0, $amounts['inferable']['ILS']);
        ?>
            <p><?= $entryLabel($kind) ?> · <?= $evidenceLabel('evidenceBefore') ?>
                <bdi dir="ltr"><?= $before === null ? '—' : esc(\App\Services\InvoiceCorrectionMoney::decimal($before).' ILS') ?></bdi>
                · <?= $evidenceLabel('evidenceAfter') ?> <bdi dir="ltr"><?= esc(\App\Services\InvoiceCorrectionMoney::decimal($after)) ?> ILS</bdi></p>
        <?php endforeach ?>
        <form method="post" action="<?= esc(site_url('finance/'.(int)$finance['id'].'/booking-evidence'), 'attr') ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="rendered_clinic_id" value="<?= (int)$bookingEvidence['clinic_id'] ?>">
            <input type="hidden" name="rendered_context" value="<?= \App\Libraries\StudioContext::marker() ?>">
            <input type="hidden" name="revision" value="<?= esc($bookingEvidence['revision'], 'attr') ?>">
            <input type="hidden" name="return_to" value="<?= esc($return_to ?? '', 'attr') ?>">
            <input type="hidden" name="correct_receipt" value="<?= (int)$selectedReceiptId ?>">
            <label><?= $evidenceLabel('reason') ?> <input name="reason" required maxlength="300"></label>
            <button class="button primary" type="submit"><?= $evidenceLabel('confirmEvidence') ?> · ILS</button>
        </form>
    <?php endif ?>
<?php endif ?>
