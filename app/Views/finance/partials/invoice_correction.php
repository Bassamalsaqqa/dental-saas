<?php
$label = static fn(string $key) => esc(lang('ReceiptLink.'.$key));
?>
<section class="receipt-links" id="invoice-correction" hidden aria-labelledby="correction-title"
    data-base="<?= esc(base_url('finance/'.(int)$finance['id'].'/payments'), 'attr') ?>"
    data-denied="<?= esc(lang('Studio.financeDenied'), 'attr') ?>"
    data-pending="<?= esc(lang('Studio.financePending'), 'attr') ?>"
    data-uncertain="<?= esc(lang('ReceiptLink.creditUncertain'), 'attr') ?>"
    data-retry="<?= $label('creditRetry') ?>"
    data-failed="<?= esc(lang('Studio.financeRequestFailed'), 'attr') ?>">
    <div class="rl-notice">
        <h3 id="correction-title" tabindex="-1"></h3>
        <p><bdi><?= esc($relatedPartyValue) ?></bdi> · <bdi><?= esc($patient['patient_id']) ?></bdi> · <bdi><?= esc($finance['transaction_id']) ?></bdi></p>
        <p data-original></p>
        <form class="rl-form" method="post">
            <fieldset data-inputs>
                <fieldset data-replace>
                    <?= view('finance/partials/replacement_terms', [
                        'values'=>['new_amount'=>'','new_date'=>'','new_method'=>''],
                        'panel'=>['manager'=>$can_backdate_correction,'clinic_today'=>$clinic_today],
                    ]) ?>
                </fieldset>
                <fieldset data-transfer>
                    <label for="replacementPatient"><?= $label('transfer') ?></label>
                    <?= view('finance/partials/destination_patient', ['isDraftOp'=>false,'panel'=>[]]) ?>
                    <p><?= esc(lang('Finance.reviewLinkedTransfer')) ?></p>
                </fieldset>
                <label class="rl-field"><?= $label('reason') ?>
                    <input name="notes" required maxlength="240" list="linked-reasons" dir="auto">
                </label>
                <datalist id="linked-reasons">
                    <option value="<?= $label('incorrectDetails') ?>"></option>
                    <option value="<?= $label('incorrectPatient') ?>"></option>
                </datalist>
                <label class="rl-field"><?= $label('noteOptional') ?>
                    <input name="detail" maxlength="240" dir="auto">
                </label>
            </fieldset>
            <div data-preview hidden tabindex="-1">
                <p><?= esc(lang('Finance.reviewLinkedPayment')) ?></p>
                <?php foreach (['before'=>'ReceiptLink.creditBefore','after'=>'ReceiptLink.creditAfterValue',
                    'due_before'=>'Finance.dueBeforeCorrection','due_after'=>'Finance.dueAfterCorrection',
                    'credit_before'=>'Finance.invoiceCreditBefore','credit_after'=>'ReceiptLink.creditAfter',
                    'advance'=>'Finance.destinationCredit','reason'=>'ReceiptLink.reason'] as $field=>$key): ?>
                    <p><strong><?= esc(lang($key)) ?></strong> <bdi data-value="<?= $field ?>"></bdi></p>
                <?php endforeach ?>
                <div data-earnings hidden>
                    <strong><?= esc(lang('Finance.providerShare')) ?></strong>
                    <div data-shares data-before="<?= $label('creditBefore') ?>" data-after="<?= $label('creditAfterValue') ?>"
                         data-paid="<?= esc(lang('InvoiceCorrections.providerPaid'), 'attr') ?>"></div>
                    <p><?= esc(lang('Finance.linkedEarningsReview')) ?></p>
                </div>
                <p data-private-earnings hidden><?= esc(lang('Finance.linkedPrivateReview')) ?></p>
            </div>
            <p id="invoice-correction-feedback" class="rl-live-feedback" role="status" hidden></p>
            <div class="rl-actions">
                <button type="submit" class="button primary" data-review><?= $label('review') ?></button>
                <button type="button" class="button primary" data-confirm data-transfer-label="<?= $label('confirm_transfer') ?>" hidden><?= $label('confirm_replace') ?></button>
                <button type="button" class="button secondary" data-back><?= $label('cancel') ?></button>
                <a hidden data-correction-history class="button secondary" href="<?= esc(workflow_context_url('finance/'.(int)$finance['id'].'?review=payments', $return_to).'#payment-history', 'attr') ?>"><?= esc(lang('Studio.financeCheckHistory')) ?></a>
            </div>
        </form>
    </div>
</section>
