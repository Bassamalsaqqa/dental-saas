<?php
$balance = $statement['patient_balance'] ?? null;
$verifiedEmpty = $kind === 'patient' && !$start && !$end && !empty($balance['verified_empty']);
$unverified = $kind === 'patient' && !$end && isset($balance['notice']);
$columns = ['opening' => 'statementOpening', 'movement' => 'statementMovement', 'closing' => $balance ? 'statementInvoiceClosing' : 'statementClosing'];
$amount = static fn(?float $value): string => $value === null
    ? lang('Finance.historicalBalanceUnavailable') : number_format($value, 2);
// The passive copy has no StudioGrid script. Reuse each escaped heading across streamed rows.
$fieldLabel = static function (string $key) use ($interactive): string {
    if ($interactive) {
        return '';
    }
    static $attributes = [];
    return $attributes[$key] ??= ' data-field-label="' . esc(lang('Finance.' . $key), 'attr') . '"';
};
?>
<section class="record-panel">
    <h2><?= esc($account['name'] . (isset($account['code']) ? ' · ' . $account['code'] : '')) ?></h2>
    <p><?php if (!$start && !$end): ?><?= esc(lang('Finance.allHistory')) ?><?php endif ?>
        <?php if ($start): ?><?= esc(lang('Finance.startDate')) ?> <bdi><?= esc($start) ?></bdi><?php endif ?>
        <?php if ($end): ?><?= esc(lang('Finance.endDate')) ?> <bdi><?= esc($end) ?></bdi><?php endif ?>
        <?php if ($statement_currency !== ''): ?>
            · <bdi><?= esc($statement_currency === 'UNKNOWN' ? lang('Finance.providerCurrencyUnknown') : $statement_currency) ?></bdi>
        <?php endif ?>
    </p>
    <?php if (isset($balance['notice'])): ?>
        <p class="form-notice"><?= esc($balance['notice']) ?></p>
        <?php foreach ($balance['verified_receipts'] ?? [] as $unit => $subtotal): ?>
            <p><?= esc(lang('Finance.verifiedReceiptCredit')) ?> <bdi dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($subtotal, $unit)) ?></bdi></p>
        <?php endforeach ?>
    <?php elseif ($balance):
        $money = static fn(string $amount): string => \App\Services\ProviderCurrencySummary::native($amount, $balance['unit']);
    ?>
        <h3><?= esc($balance['label']) ?> <bdi dir="ltr"><?= esc($money($balance['net'])) ?></bdi></h3>
        <?php if ($interactive && $verifiedEmpty): ?>
            <p><?= esc(lang('Finance.statementEmptyAllHistory')) ?></p>
        </section>
        <?php return; endif ?>
        <p><?= esc(lang('Finance.invoiceOutstanding')) ?> <bdi dir="ltr"><?= esc($money($balance['gross'])) ?></bdi>
            · <?= esc(lang('Finance.unappliedMoney')) ?> <bdi dir="ltr"><?= esc($money($balance['credit'])) ?></bdi></p>
    <?php endif ?>
    <p><?= esc($kind === 'provider' ? lang('Finance.statementProviderUnits') : lang('Finance.statementBaseUnits')) ?></p>
    <p><?= esc(lang('Finance.statementMovementHelp')) ?></p>
    <?php if ($kind === 'salary'): ?><p><?= esc(lang('Finance.statementSalaryHistory')) ?></p><?php endif ?>
    <?php if ($statement['totals']): ?>
        <table data-stack-records class="studio-grid" role="table">
            <caption><?= esc(lang($unverified ? 'Finance.statementPartialTotals' : 'Finance.statementTotals')) ?></caption>
            <thead role="rowgroup"><tr role="row">
                <th scope="col" role="columnheader"><?= esc(lang('Finance.currency')) ?></th>
                <?php foreach ($columns as $label): ?><th scope="col" role="columnheader"><?= esc(lang('Finance.' . $label)) ?></th><?php endforeach ?>
            </tr></thead>
            <tbody role="rowgroup">
                <?php foreach ($statement['totals'] as $currency => $values): ?>
                    <tr role="row">
                        <th scope="row" role="rowheader"<?= $fieldLabel('currency') ?>><bdi><?= esc($currency === 'UNKNOWN' ? lang('Finance.providerCurrencyUnknown') : $currency) ?></bdi></th>
                        <?php foreach ($columns as $key => $label): ?><td role="cell"<?= $fieldLabel($label) ?>><bdi><?= esc($amount($values[$key])) ?></bdi></td><?php endforeach ?>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    <?php endif ?>
    <?php if (!$statement['rows_count'] && !$statement['events_count']): ?>
        <p><?= esc(lang($end ? 'Finance.statementEmpty' : ($verifiedEmpty ? 'Finance.statementEmptyAllHistory' : 'Finance.statementNoResults'))) ?></p>
    <?php elseif ($rows): ?>
        <div class="statement-scroll" role="region" tabindex="0" aria-label="<?= esc(lang('Finance.statementDocuments'), 'attr') ?>">
            <table data-stack-records class="studio-grid statement-documents" role="table">
                <caption><?= esc(lang('Finance.statementDocuments')) ?></caption>
                <thead role="rowgroup"><tr role="row">
                    <?php foreach (['transactionId', 'transactionDate', 'currency', ...array_values($columns)] as $label): ?>
                        <th scope="col" role="columnheader"><?= esc(lang('Finance.' . $label)) ?></th>
                    <?php endforeach ?>
                    <?php if ($interactive && $current_settlements): ?><th scope="col"><?= esc(lang('Finance.remainingNow')) ?></th><?php endif ?>
                </tr></thead>
                <tbody role="rowgroup">
                    <?php foreach ($rows as $row): ?>
                        <tr role="row">
                            <th scope="row" role="rowheader"<?= $fieldLabel('transactionId') ?>>
                                <?php if ($interactive): ?>
                                    <?php $anchor = $kind === 'provider' ? 'provider-allocation-' . $row['id'] : 'finance-settlement'; ?>
                                    <a href="<?= esc(workflow_context_url('finance/' . $row['finance_id'], $statement_return) . '#' . $anchor, 'attr') ?>"><?= esc($row['reference']) ?></a>
                                <?php else: ?>
                                    <?= esc($row['reference']) ?>
                                <?php endif ?>
                            </th>
                            <td role="cell"<?= $fieldLabel('transactionDate') ?>><bdi dir="ltr"><?= esc($row['document_date']) ?></bdi></td>
                            <td role="cell"<?= $fieldLabel('currency') ?>><bdi><?= esc($row['currency'] === 'UNKNOWN' ? lang('Finance.providerCurrencyUnknown') : $row['currency']) ?></bdi></td>
                            <?php foreach ($columns as $key => $label): ?><td role="cell"<?= $fieldLabel($label) ?>><bdi><?= esc($amount($row[$key])) ?></bdi></td><?php endforeach ?>
                            <?php if ($interactive && $current_settlements): ?>
                                <td>
                                    <?php if (isset($current_settlements[$row['id']])): ?>
                                        <?php $action = $kind === 'provider' ? 'record-provider-payment-' . $row['id'] : 'record-payment'; ?>
                                        <?php $target = 'finance/' . $row['finance_id'];
                                        if ($kind === 'salary') {
                                            $target .= '?salary_group=' . substr($account['key'], -64);
                                        } ?>
                                        <div class="statement-settlement">
                                            <strong><bdi dir="ltr"><?= esc($current_settlements[$row['id']]) ?></bdi></strong>
                                            <?php $offerHere = $kind === 'patient' && in_array((int)$row['finance_id'], $creditOffer['targets'] ?? [], true); ?>
                                            <?php if ($offerHere): ?>
                                                <?= view('finance/partials/credit_offer', ['offer'=>$creditOffer + ['target'=>$row['finance_id']]]) ?>
                                            <?php endif ?>
                                            <a class="button secondary" href="<?= esc(workflow_context_url($target, $statement_return) . '#' . $action, 'attr') ?>">
                                                <?= esc(lang($offerHere ? 'ReceiptLink.receiveNewPayment' : ($kind === 'patient' ? 'Finance.receiveInvoicePayment' : 'Finance.recordPayment'))) ?>
                                            </a>
                                        </div>
                                    <?php endif ?>
                                </td>
                            <?php endif ?>

                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        </div>
    <?php endif ?>
</section>
<section class="record-panel" id="statement-events">
    <h2><?= esc(lang('Finance.statementEvents')) ?></h2>
    <?php if ($statement['undated_expense_cash']): ?><p><?= esc(lang('Finance.undatedExpenseCash')) ?></p><?php endif ?>
    <?php if (!$events): ?>
        <p><?= esc(lang('Finance.statementNoEvents')) ?></p>
    <?php else: ?>
        <div class="statement-scroll" role="region" tabindex="0" aria-label="<?= esc(lang('Finance.statementEvents'), 'attr') ?>">
            <table data-stack-records class="studio-grid statement-documents" role="table">
                <thead role="rowgroup"><tr role="row">
                    <?php foreach (['transactionId', 'date', 'type', 'statementBaseMovement', 'statementOriginalAmount', 'currency', 'method'] as $label): ?>
                        <th scope="col" role="columnheader"><?= esc(lang('Finance.' . $label)) ?></th>
                    <?php endforeach ?>
                </tr></thead>
                <tbody role="rowgroup">
                <?php foreach ($events as $event): ?>
                    <tr role="row">
                        <th scope="row" role="rowheader"<?= $fieldLabel('transactionId') ?>>
                            <?php if ($interactive && $event['finance_id']): ?>
                                <?php
                                $source = $event['event_source'] ?? '';
                                $eventAnchor = match (true) {
                                    !empty($event['provider_payout_id']) => 'provider-allocation-' . (int) $event['provider_payout_id'],
                                    ($source === 'invoice_settlement' || $source === 'expense_settlement') && !empty($event['id'])
                                        => 'receipt-' . (int) $event['id'],
                                    $source === 'direct_transaction' && ($event['event_type'] === 'payment' || !empty($event['original_id']))
                                        => 'receipt-links',
                                    default => 'finance-settlement',
                                };
                                ?>
                                <a href="<?= esc(workflow_context_url('finance/' . $event['finance_id'], $statement_return) . '#' . $eventAnchor, 'attr') ?>"><?= esc($event['reference']) ?></a>
                            <?php else: ?>
                                <?= esc($event['reference']) ?>
                            <?php endif ?>
                        </th>
                        <td role="cell"<?= $fieldLabel('date') ?>><bdi dir="ltr"><?= esc($event['report_date']) ?></bdi></td>
                        <td role="cell"<?= $fieldLabel('type') ?>><?= esc(lang('Finance.' . ($event['event_type'] === 'provider_payout_payment' ? 'providerPayout' : $event['event_type']))) ?></td>
                        <td role="cell"<?= $fieldLabel('statementBaseMovement') ?>><bdi><?= esc($amount($event['signed_amount_base'])) ?><?= $event['signed_amount_base'] !== null ? ' ' . esc($event['base_currency']) : '' ?></bdi></td>
                        <td role="cell"<?= $fieldLabel('statementOriginalAmount') ?>><bdi><?= esc($amount($event['amount_original'])) ?></bdi></td>
                        <td role="cell"<?= $fieldLabel('currency') ?>><bdi><?= esc($event['currency'] === 'UNKNOWN' ? lang('Finance.providerCurrencyUnknown') : $event['currency']) ?></bdi></td>
                        <td role="cell"<?= $fieldLabel('method') ?>><?= esc(\App\Services\FinanceDocumentSummary::method($event['payment_method'] ?? null)) ?></td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
        </div>
    <?php endif ?>
</section>
