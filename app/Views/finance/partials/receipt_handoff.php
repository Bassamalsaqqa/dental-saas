<section class="money-context-note receive-invoices" data-payment-only <?= $isPayment ? '' : 'hidden' ?>>
    <?php if (empty($offerAllocation)): ?><p><?= esc(lang('Finance.otherMoneyReceivedHelp')) ?></p><?php endif ?>
    <?php if (!empty($canReceiveInvoicePayment)): ?>
        <?php
        $statementUrl = base_url('finance/statements?' . http_build_query([
            'kind' => 'patient', 'task' => 'receive',
            'account' => preg_match('/^[1-9][0-9]*$/D', $receiptPatientId) ? $receiptPatientId : null,
        ]));
        $handoff = ['sourceReview'=>lang('Finance.sourceReviewRequired'), 'unavailable' => lang('Finance.currentBalanceUnavailable'), 'fields' => \App\Services\ReceiptDraft::FIELDS, 'summary' => lang('ReceiptHandoff.summary', ['count' => '%COUNT%', 'total' => '%TOTAL%']),
            'loading' => lang('Studio.loadingList'), 'remaining' => lang('Finance.remainingNow')];
        if (!empty($offerAllocation) && ($paymentDraft['after_payment'] ?? '') === 'distribute') {
            $handoff['draft'] = ['patient'=>$paymentDraft['patient_id'], 'rows'=>$paymentDraft['distribution'] ?? []];
        }
        foreach (['applied', 'creditLeft', 'invalidSplit', 'splitExcess', 'changedSplit', 'missingSplit', 'none', 'uncertain', 'incompatible', 'failed', 'loadFailed', 'draftFailed', 'attachment', 'separate'] as $label) {
            $handoff[$label] = lang('ReceiptHandoff.' . $label);
        }
        ?>
        <div data-receipt-handoff="<?= esc(json_encode($handoff, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'attr') ?>"
             data-module="<?= esc(base_url('assets/js/studio-receipt-handoff.js') . '?v=' . asset_version('assets/js/studio-receipt-handoff.js'), 'attr') ?>"
             data-draft-url="<?= esc(base_url('finance/receipt-draft'), 'attr') ?>"
             data-finance-url="<?= esc(base_url('finance'), 'attr') ?>"
             data-returned="<?= (int) !empty($receiptReturned) ?>">
            <div class="management-actions" data-invoice-offer hidden aria-live="polite">
                <strong><?= esc(lang('ReceiptLink.availableCredit')) ?> <bdi dir="ltr"></bdi></strong>
                <a class="button primary" data-credit-base="<?= esc(site_url('patient'), 'attr') ?>"><?= esc(lang('ReceiptLink.applyCredit')) ?></a>
                <span><?= esc(lang('ReceiptLink.creditAccess')) ?></span>
                <button class="button secondary" type="button"><?= esc(lang('ReceiptLink.receiveNewPayment')) ?></button>
            </div>
            <p role="status" aria-live="polite" tabindex="-1" data-invoice-status></p>
            <?php if (!empty($offerAllocation)): ?>
                <input type="hidden" name="payment_preview" value="1">
                <label data-invoice-fallback<?= $isPayment ? '' : ' hidden' ?>>
                    <input type="checkbox" name="after_payment" value="credit" data-invoice-separate<?= $isPayment ? '' : ' disabled' ?>>
                    <?= esc(lang('ReceiptHandoff.withoutInvoice')) ?>
                </label>
                <p data-invoice-limited hidden><?= esc(lang('ReceiptHandoff.limited')) ?></p>
                <?php $keepCredit = ($paymentDraft['after_payment'] ?? '') === 'credit'; ?>
                <fieldset data-invoice-distribution disabled hidden>
                    <legend><?= esc(lang('Finance.receiveInvoicePayment')) ?></legend>
                    <label><input type="radio" name="after_payment" value="distribute" <?= !$keepCredit ? 'checked' : '' ?>> <?= esc(lang('ReceiptHandoff.distribute')) ?></label>
                    <label><input type="radio" name="after_payment" value="credit" <?= $keepCredit ? 'checked' : '' ?>> <?= esc(lang('ReceiptHandoff.continue')) ?></label>
                    <fieldset data-invoice-editor disabled hidden>
                        <legend><?= esc(lang('ReceiptHandoff.oldest')) ?></legend>
                        <div data-invoice-rows></div>
                        <button class="button secondary" type="button" data-invoice-more hidden><?= esc(lang('ReceiptHandoff.more')) ?></button>
                        <button class="button secondary" type="button" data-invoice-suggest><?= esc(lang('ReceiptHandoff.suggest')) ?></button>
                        <input type="hidden" data-invoice-credit name="distribution[credit]">
                        <p data-invoice-summary role="status" tabindex="-1"></p>
                    </fieldset>
                </fieldset>
            <?php endif ?>
            <div class="money-export-actions">
                <a data-patient-statement href="<?= esc($statementUrl, 'attr') ?>"<?= !empty($receiptInDrawer) ? ' hidden' : '' ?>><?= esc(lang('ReceiptHandoff.choose')) ?></a>
                <button class="button secondary" type="button" data-invoice-continue hidden><?= esc(lang('ReceiptHandoff.withoutInvoice')) ?></button>
                <button class="button secondary" type="button" data-invoice-retry hidden><?= esc(lang('ReceiptHandoff.retry')) ?></button>
                <a data-invoice-review target="_blank" rel="noopener" hidden><?= esc(lang('ReceiptHandoff.review')) ?></a>
            </div>
            <div data-invoice-options hidden>
                <ul></ul>
                <div class="money-export-actions">
                    <button type="button" class="button secondary" data-invoice-prev><?= esc(lang('Finance.previous')) ?></button>
                    <button type="button" class="button secondary" data-invoice-next><?= esc(lang('Finance.next')) ?></button>
                </div>
            </div>
        </div>
    <?php else: ?>
        <p><?= esc(lang('ReceiptHandoff.denied')) ?></p>
    <?php endif ?>
</section>
