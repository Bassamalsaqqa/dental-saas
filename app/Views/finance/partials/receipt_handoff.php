<section class="money-context-note receive-invoices" data-payment-only <?= $isPayment ? '' : 'hidden' ?>>
    <p><?= esc(lang('Finance.otherMoneyReceivedHelp')) ?></p>
    <?php if (!empty($canReceiveInvoicePayment)): ?>
        <?php
        $statementUrl = base_url('finance/statements?' . http_build_query([
            'kind' => 'patient', 'task' => 'receive',
            'account' => preg_match('/^[1-9][0-9]*$/D', $receiptPatientId) ? $receiptPatientId : null,
        ]));
        $handoff = ['fields' => \App\Services\ReceiptDraft::FIELDS, 'summary' => lang('ReceiptHandoff.summary', ['count' => '%COUNT%', 'total' => '%TOTAL%']),
            'loading' => lang('Studio.loadingList'), 'remaining' => lang('Finance.remainingNow')];
        foreach (['none', 'uncertain', 'incompatible', 'failed', 'loadFailed', 'draftFailed', 'attachment', 'separate'] as $label) {
            $handoff[$label] = lang('ReceiptHandoff.' . $label);
        }
        ?>
        <div data-receipt-handoff="<?= esc(json_encode($handoff, JSON_UNESCAPED_UNICODE), 'attr') ?>"
             data-module="<?= esc(base_url('assets/js/studio-receipt-handoff.js') . '?v=' . asset_version('assets/js/studio-receipt-handoff.js'), 'attr') ?>"
             data-draft-url="<?= esc(base_url('finance/receipt-draft'), 'attr') ?>"
             data-finance-url="<?= esc(base_url('finance'), 'attr') ?>"
             data-returned="<?= (int) !empty($receiptReturned) ?>">
            <p role="status" aria-live="polite" tabindex="-1" data-invoice-status></p>
            <div class="money-export-actions">
                <a data-patient-statement href="<?= esc($statementUrl, 'attr') ?>"<?= !empty($receiptInDrawer) ? ' hidden' : '' ?>><?= esc(lang('ReceiptHandoff.choose')) ?></a>
                <button class="button secondary" type="button" data-invoice-continue hidden><?= esc(lang('ReceiptHandoff.continue')) ?></button>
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
