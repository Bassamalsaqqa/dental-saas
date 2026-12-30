<?php
$canEditLedger = $v4Can('finance', 'edit');
foreach ($financialLedgerRows as $ledgerRow):
    $rowAmount = (float) ($ledgerRow['amount'] ?? 0);
    $isSettlementRow = ($ledgerRow['row_kind'] ?? '') === 'settlement';
    $settlementPaymentId = $isSettlementRow ? (int) ($ledgerRow['payment_id'] ?? 0) : 0;
    $settlementParentType = strtolower((string) ($ledgerRow['parent_type'] ?? 'invoice'));
    $baseRecordUrl = workflow_context_url('finance/' . $ledgerRow['finance_id'], $ledgerReturnTo);
    $reviewCurrency = \App\Services\ProviderCurrencySummary::currency($ledgerRow['booked_unit'] ?? null) === 'UNKNOWN';
    $recordUrl = $isSettlementRow
        ? ($settlementParentType === 'payment' && !$reviewCurrency
            ? $baseRecordUrl . '#receipt-links'
            : ($settlementPaymentId > 0 ? $baseRecordUrl . '#receipt-' . $settlementPaymentId : $baseRecordUrl))
        : $baseRecordUrl . ($reviewCurrency ? '#currency-review' : '');
?>
    <tr class="patient-record-row" data-href="<?= esc($recordUrl, 'attr') ?>" data-date="<?= esc($ledgerRow['document_date_iso']) ?>" data-ledger-row="<?= esc($ledgerRow['row_id'] ?? '', 'attr') ?>">
        <td id="ledger-date-<?= esc($ledgerRow['row_id'], 'attr') ?>">
            <?php if (!empty($ledgerRow['collection_date']) && !empty($ledgerRow['posting_date'])
                && $ledgerRow['collection_date'] !== $ledgerRow['posting_date']): ?>
                <?= esc(lang('Finance.postedOn')) ?> <bdi dir="ltr"><?= esc(formatDate($ledgerRow['posting_date'])) ?></bdi>
                <small><?= esc(lang('Finance.collectedOn')) ?> <bdi dir="ltr"><?= esc(formatDate($ledgerRow['collection_date'])) ?></bdi></small>
            <?php else: ?>
                <?= !empty($ledgerRow['document_date']) ? esc(formatDate($ledgerRow['document_date'])) : esc(lang('UI.patientNa')) ?>
            <?php endif ?>
        </td>
        <td>
            <div class="patient-record-title"><?= esc($ledgerRow['record_label']) ?></div>
            <?php if ($ledgerRow['record_note'] !== ''): ?>
                <div class="patient-record-subtitle"><?= esc($ledgerRow['record_note']) ?></div>
            <?php endif ?>
        </td>
        <td>
            <div class="patient-record-title" id="ledger-ref-<?= esc($ledgerRow['row_id'], 'attr') ?>"><bdi><?= esc($ledgerRow['reference']) ?></bdi></div>
            <?php if ($settlementPaymentId > 0): ?>
                <span><?= esc(lang('Finance.paymentRecordReference')) ?> <bdi dir="ltr">#<?= $settlementPaymentId ?></bdi></span>
            <?php endif ?>
        </td>
        <?php if ($showSources): ?>
        <td class="ledger-source">
            <?php foreach ($ledgerRow['clinical_sources'] ?? [] as $source): ?>
                <?php if (empty($source['url'])): ?>
                    <span><?= esc($source['label']) ?></span>
                <?php else: ?>
                    <a href="<?= esc($source['url'], 'attr') ?>"><?= esc($source['label']) ?></a>
                <?php endif ?>
            <?php endforeach ?>
            <?php foreach ($ledgerRow['provider_payouts'] ?? [] as $share): ?>
                <a href="<?= esc($share['url'], 'attr') ?>">
                    <span><?= esc(lang('UI.patientProviderCompensation')) ?> · <?= esc($share['provider_name']) ?></span>
                    <bdi dir="ltr"><?= esc($share['share_text']) ?></bdi>
                </a>
            <?php endforeach ?>
        </td>
        <?php endif ?>
        <td>
            <bdi dir="ltr" id="ledger-amount-<?= esc($ledgerRow['row_id'], 'attr') ?>"><?= esc(\App\Services\ProviderCurrencySummary::native($rowAmount, $ledgerRow['booked_unit'] ?? null)) ?></bdi>
            <?php if (!empty($ledgerRow['receipt_status']['effective'])): $rs = $ledgerRow['receipt_status']; ?>
                <?php if (!empty($rs['unknown'])): ?>
                    <small><?= esc(lang('Finance.historicalBalanceUnavailable')) ?></small>
                <?php else: ?>
                    <?php if ($rs['refund_base'] !== '0.00'): ?>
                        <small><?= esc(lang('Finance.linkedRefund')) ?> <bdi dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($rs['refund_base'], $rs['currency'])) ?></bdi></small>
                    <?php endif ?>
                    <small><?= esc(lang('ReceiptLink.netBacked')) ?> <bdi dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($rs['net_base'], $rs['currency'])) ?></bdi></small>
                <?php endif ?>
            <?php endif ?>
        </td>
        <td><?= esc($ledgerRow['method_label']) ?></td>
        <td><?= $ledgerRow['status_label'] === $ledgerRow['record_label'] ? '—' : esc($ledgerRow['status_label']) ?></td>
        <td>
            <div class="patient-table-actions" role="group" aria-labelledby="<?= esc('ledger-ref-'.$ledgerRow['row_id'].' ledger-date-'.$ledgerRow['row_id'].' ledger-amount-'.$ledgerRow['row_id'], 'attr') ?>">
                <a href="<?= esc($recordUrl, 'attr') ?>" data-ledger-action="view" class="patient-table-action"><?= esc(lang($reviewCurrency ? 'Finance.reviewCurrency' : 'UI.patientView')) ?></a>
                <?php if (!empty($ledgerRow['can_review_invoice'])): ?>
                    <a class="patient-table-action" data-ledger-action="invoice-corrections"
                       href="<?= esc(site_url('finance/' . (int) $ledgerRow['finance_id'] . '/corrections'), 'attr') ?>"><?= esc(lang('InvoiceCorrections.title')) ?></a>
                <?php endif; ?>
                <?php if (!empty($ledgerRow['can_pay']) && $canEditLedger): ?>
                    <?php $useCredit = $offerCredit && in_array((int)$ledgerRow['finance_id'], $patient_account['credit_offer']['targets'], true); ?>
                    <?php if ($useCredit): ?>
                        <?= view('finance/partials/credit_offer', ['offer'=>$patient_account['credit_offer']
                            + ['target'=>(int)$ledgerRow['finance_id'], 'return'=>$ledgerReturnTo]]) ?>
                    <?php endif ?>
                    <?php if (!$useCredit || empty($coveredCredit)): ?>
                        <a href="<?= esc($baseRecordUrl . '#record-payment', 'attr') ?>" data-ledger-action="pay" class="patient-table-action"><?= esc(lang($useCredit ? 'ReceiptLink.receiveNewPayment' : 'Finance.payInvoice')) ?></a>
                    <?php endif ?>
                <?php endif; ?>
                <?php if (!empty($ledgerRow['can_correct_settlement']) && $settlementPaymentId > 0 && $canEditLedger): ?>
                    <a class="patient-table-action" data-ledger-action="correct"
                       href="<?= esc($baseRecordUrl . (str_contains($baseRecordUrl, '?') ? '&' : '?') . 'correct_receipt='.$settlementPaymentId.'#receipt-'.$settlementPaymentId, 'attr') ?>"><?= esc(lang('ReceiptLink.editCorrect')) ?></a>
                    <details class="ledger-payment-actions"><summary class="patient-table-action"><?= esc(lang('ReceiptLink.moreActions')) ?></summary>
                    <?php foreach (!empty($ledgerRow['can_void_settlement']) ? ['refund', 'void'] : ['refund'] as $op):
                        $url = $baseRecordUrl . (str_contains($baseRecordUrl, '?') ? '&' : '?')
                            . 'receipt_action='.$op.'&correct_receipt='.$settlementPaymentId.'#receipt-'.$settlementPaymentId; ?>
                        <a href="<?= esc($url, 'attr') ?>" data-ledger-action="<?= $op ?>" class="patient-table-action"><?= esc(lang('ReceiptLink.'.$op)) ?></a>
                    <?php endforeach ?>
                    </details>
                <?php elseif (!empty($ledgerRow['can_correct']) && $canEditLedger): ?>
                    <?php
                    $correction = $baseRecordUrl . (str_contains($baseRecordUrl, '?') ? '&' : '?') . 'correct=1';
                    $operations = $ledgerRow['operations'] ?? [];
                    $secondary = array_intersect(['move','release','transfer','refund','void'], $operations);
                    $primary = $operations ? array_intersect(['apply','replace'], $operations) : ['correct'];
                    $paymentLink = static function (string $op) use ($correction): void {
                        $url = $correction . ($op === 'correct' ? '' : '&receipt_action='.$op) . '#receipt-links'; ?>
                        <a href="<?= esc($url, 'attr') ?>" data-ledger-action="<?= esc($op) ?>" class="patient-table-action"><?= esc(lang('ReceiptLink.'.$op)) ?></a>
                    <?php };
                    foreach ($primary as $op) $paymentLink($op);
                    if ($secondary): ?>
                        <details class="ledger-payment-actions">
                            <summary class="patient-table-action"><?= esc(lang('ReceiptLink.morePaymentActions')) ?></summary>
                            <?php foreach ($secondary as $op) $paymentLink($op); ?>
                        </details>
                    <?php endif ?>
                <?php endif; ?>
            </div>
            <?php if (!empty($ledgerRow['restriction_reason'])): ?>
                <small class="patient-ledger-reason"><?= esc($ledgerRow['restriction_reason']) ?></small>
            <?php endif; ?>
        </td>
    </tr>
<?php endforeach; ?>
