<?php
$columns = ['opening' => 'statementOpening', 'movement' => 'statementMovement', 'closing' => 'statementClosing'];
$amount = static fn(?float $value): string => $value === null
    ? lang('Finance.historicalBalanceUnavailable') : number_format($value, 2);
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
    <p><?= esc($kind === 'provider' ? lang('Finance.statementProviderUnits') : lang('Finance.statementBaseUnits')) ?></p>
    <p><?= esc(lang('Finance.statementMovementHelp')) ?></p>
    <?php if ($kind === 'salary'): ?><p><?= esc(lang('Finance.statementSalaryHistory')) ?></p><?php endif ?>
    <?php if ($statement['totals']): ?>
        <table class="studio-grid">
            <caption><?= esc(lang('Finance.statementTotals')) ?></caption>
            <thead><tr>
                <th scope="col"><?= esc(lang('Finance.currency')) ?></th>
                <?php foreach ($columns as $label): ?><th scope="col"><?= esc(lang('Finance.' . $label)) ?></th><?php endforeach ?>
            </tr></thead>
            <tbody>
                <?php foreach ($statement['totals'] as $currency => $values): ?>
                    <tr>
                        <th scope="row"><bdi><?= esc($currency === 'UNKNOWN' ? lang('Finance.providerCurrencyUnknown') : $currency) ?></bdi></th>
                        <?php foreach ($columns as $key => $label): ?><td><bdi><?= esc($amount($values[$key])) ?></bdi></td><?php endforeach ?>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    <?php endif ?>
    <?php if (!$rows): ?>
        <p><?= esc(lang('Finance.statementEmpty')) ?></p>
    <?php else: ?>
        <div class="statement-scroll" role="region" tabindex="0" aria-label="<?= esc(lang('Finance.statementDocuments'), 'attr') ?>">
            <table class="studio-grid statement-documents">
                <caption><?= esc(lang('Finance.statementDocuments')) ?></caption>
                <thead><tr>
                    <?php foreach (['transactionId', 'transactionDate', 'currency', ...array_values($columns)] as $label): ?>
                        <th scope="col"><?= esc(lang('Finance.' . $label)) ?></th>
                    <?php endforeach ?>
                    <?php if ($interactive && $current_settlements): ?><th scope="col"><?= esc(lang('Finance.statementSettlementNow')) ?></th><?php endif ?>
                </tr></thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <th scope="row">
                                <?php if ($interactive): ?>
                                    <?php $anchor = $kind === 'provider' ? 'provider-allocation-' . $row['id'] : 'finance-settlement'; ?>
                                    <a href="<?= esc(workflow_context_url('finance/' . $row['finance_id'], $statement_return) . '#' . $anchor, 'attr') ?>"><?= esc($row['reference']) ?></a>
                                <?php else: ?>
                                    <?= esc($row['reference']) ?>
                                <?php endif ?>
                            </th>
                            <td><bdi dir="ltr"><?= esc($row['document_date']) ?></bdi></td>
                            <td><bdi><?= esc($row['currency'] === 'UNKNOWN' ? lang('Finance.providerCurrencyUnknown') : $row['currency']) ?></bdi></td>
                            <?php foreach ($columns as $key => $label): ?><td><bdi><?= esc($amount($row[$key])) ?></bdi></td><?php endforeach ?>
                            <?php if ($interactive && $current_settlements): ?>
                                <td>
                                    <?php if (isset($current_settlements[$row['id']])): ?>
                                        <?php $action = $kind === 'provider' ? 'record-provider-payment-' . $row['id'] : 'record-payment'; ?>
                                        <?php $target = 'finance/' . $row['finance_id'];
                                        if ($kind === 'salary') {
                                            $target .= '?salary_group=' . substr($account['key'], -64);
                                        } ?>
                                        <a class="button secondary" href="<?= esc(workflow_context_url($target, $statement_return) . '#' . $action, 'attr') ?>">
                                            <?= esc(lang('Finance.recordPayment')) ?> <bdi><?= esc($current_settlements[$row['id']]) ?></bdi>
                                        </a>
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
            <table class="studio-grid statement-documents">
                <thead><tr>
                    <?php foreach (['transactionId', 'date', 'type', 'statementBaseMovement', 'statementOriginalAmount', 'currency'] as $label): ?>
                        <th scope="col"><?= esc(lang('Finance.' . $label)) ?></th>
                    <?php endforeach ?>
                </tr></thead>
                <tbody>
                <?php foreach ($events as $event): ?>
                    <tr>
                        <th scope="row">
                            <?php if ($interactive && $event['finance_id']): ?>
                                <?php $anchor = $event['provider_payout_id'] ? 'provider-allocation-' . $event['provider_payout_id'] : 'finance-settlement'; ?>
                                <a href="<?= esc(workflow_context_url('finance/' . $event['finance_id'], $statement_return) . '#' . $anchor, 'attr') ?>"><?= esc($event['reference']) ?></a>
                            <?php else: ?>
                                <?= esc($event['reference']) ?>
                            <?php endif ?>
                        </th>
                        <td><bdi dir="ltr"><?= esc($event['report_date']) ?></bdi></td>
                        <td><?= esc(lang('Finance.' . ($event['event_type'] === 'provider_payout_payment' ? 'providerPayout' : $event['event_type']))) ?></td>
                        <td><bdi><?= esc($amount($event['signed_amount_base'])) ?><?= $event['signed_amount_base'] !== null ? ' ' . esc($event['base_currency']) : '' ?></bdi></td>
                        <td><bdi><?= esc($amount($event['amount_original'])) ?></bdi></td>
                        <td><bdi><?= esc($event['currency'] === 'UNKNOWN' ? lang('Finance.providerCurrencyUnknown') : $event['currency']) ?></bdi></td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
        </div>
    <?php endif ?>
</section>
