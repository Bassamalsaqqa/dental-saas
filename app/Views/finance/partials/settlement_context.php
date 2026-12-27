<?php // Canonical tenant-scoped server facts only. No client balance calculations.
$refundTask = ($financeTaskKind ?? 'payment') === 'refund';
$balanceLabel = $refundTask ? 'Studio.financeRefundable' : ($isInvoice ? 'Finance.remainingNow' : 'Finance.balanceDue');
?>
<section class="finance-task-context" aria-label="<?= esc(lang('Finance.financeTransaction'), 'attr') ?>">
    <div class="finance-task-identity">
        <strong><bdi><?= esc($relatedPartyValue ?: lang('Finance.unknown')) ?></bdi></strong>
        <?php if ($isInvoice && !empty($patient['patient_id'])): ?>
            <span><bdi dir="ltr"><?= esc($patient['patient_id']) ?></bdi></span>
        <?php endif ?>
        <span><bdi><?= esc($finance['transaction_id'] ?? ('#' . $finance['id'])) ?></bdi>
            <?php if (!empty($finance['invoice_number'])): ?> · <bdi><?= esc($finance['invoice_number']) ?></bdi><?php endif ?>
        </span>
    </div>
    <dl>
        <div>
            <dt><?= esc(lang('Finance.totalAmount')) ?></dt>
            <dd><bdi dir="ltr" data-settlement-fact="total"><?= number_format((float) ($finance['correction_position']['corrected_charge'] ?? $totalAmount), 2) ?> <?= esc($documentUnit ?? $baseCurrency) ?></bdi></dd>
        </div>
        <div>
            <dt><?= esc(lang('Finance.paidToDate')) ?></dt>
            <dd><bdi dir="ltr" data-settlement-fact="paid"><?= esc($settlementRows['settledAfterTransfers'] ?? $settlementRows['totalSettled'] ?? $expenseRows['paidToDate'] ?? lang('Finance.unknown')) ?></bdi></dd>
        </div>
        <div>
            <dt><?= esc(lang($balanceLabel)) ?></dt>
            <dd><bdi dir="ltr" data-settlement-fact="<?= $refundTask ? 'refundable' : 'due' ?>"><?= isset($refundable_cash) || !$refundTask ? number_format((float) ($refundTask ? $refundable_cash : $balanceDue), 2) : esc(lang('Finance.unknown')) ?> <?= esc($documentUnit ?? $baseCurrency) ?></bdi></dd>
        </div>
    </dl>
    <p><?= esc(lang('Studio.financeCheckAgain')) ?></p>
</section>
