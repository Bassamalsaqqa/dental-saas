<?php
use App\Services\FinanceDocumentSummary;
use App\Services\ProviderCurrencySummary;

$ledger_rows ??= [];
$eventQuery = $event_query ?? '';
$eventDirection = $event_direction ?? '';
$eventCount = $event_count ?? count($ledger_rows);
$eventPage = $event_page ?? 1;
$eventSize = $event_size ?? 100;
$eventUrl = static fn(int $page): string => base_url('finance/reports?' . http_build_query([
    'detail' => $detail ?? '', 'start_date' => $start_date, 'end_date' => $end_date,
    'event_q' => $eventQuery, 'event_direction' => $eventDirection, 'event_page' => $page, 'event_size' => $eventSize,
])) . '#analysis-events';
?>
<section class="record-panel analysis-ledger">
    <?php if (($detail ?? '') === 'billed'): ?>
        <table class="studio-grid" data-stack-records>
            <thead><tr>
                <?php foreach (['invoice','transactionDate','amount'] as $key): ?>
                    <th scope="col"><?= esc(lang('Finance.' . $key)) ?></th>
                <?php endforeach ?>
            </tr></thead>
            <tbody>
                <?php foreach (array_slice($ledger_rows, 0, $eventSize) as $row): ?>
                    <tr>
                        <td><?php if ($canViewFinance): ?>
                            <a href="<?= esc(workflow_context_url('finance/' . (int) $row['id']), 'attr') ?>"><?= esc($row['transaction_id']) ?></a>
                        <?php else: ?><?= esc($row['transaction_id']) ?><?php endif ?></td>
                        <td><bdi><?= esc(formatDate($row['issued_on'])) ?></bdi></td>
                        <td><bdi><?= esc($row['billed'] === null ? lang('Finance.historicalBalanceUnavailable')
                            : ProviderCurrencySummary::native($row['billed'], $row['booked_currency'])) ?></bdi></td>
                    </tr>
                <?php endforeach ?>
                <?php if (!$ledger_rows): ?><tr><td colspan="3"><?= esc(lang('Finance.noDataAvailable')) ?></td></tr><?php endif ?>
            </tbody>
        </table>
    <?php else: ?>
    <header class="analysis-section-heading">
        <div><h2><?= esc(lang('Finance.externalCashEvents')) ?></h2><p><?= esc(lang('Studio.analysisLedgerHelp')) ?></p></div>
        <span><?= (int) $eventCount ?> <?= esc(lang((int) $eventCount === 1 ? 'Finance.externalCashEvent' : 'Finance.externalCashEvents')) ?></span>
    </header>
    <form class="analysis-event-tools" method="get" action="<?= esc(base_url('finance/reports') . '#analysis-events', 'attr') ?>">
        <input type="hidden" name="detail" value="<?= esc($detail ?? '', 'attr') ?>">
        <input type="hidden" name="start_date" value="<?= esc($start_date, 'attr') ?>">
        <input type="hidden" name="end_date" value="<?= esc($end_date, 'attr') ?>">
        <label><?= esc(lang('Finance.search')) ?><input name="event_q" type="search" maxlength="120" value="<?= esc($eventQuery, 'attr') ?>"></label>
        <label><?= esc(lang('Finance.type')) ?>
            <select name="event_direction">
                <?php foreach (['' => 'allCashEvents', 'in' => 'moneyReceived', 'out' => 'moneyPaid'] as $key => $label): ?>
                    <option value="<?= esc($key, 'attr') ?>" <?= $key === $eventDirection ? 'selected' : '' ?>><?= esc(lang('Finance.' . $label)) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label><?= esc(lang('Studio.showRecords')) ?>
            <select name="event_size">
                <?php foreach ([25, 50, 100] as $size): ?>
                    <option value="<?= $size ?>" <?= $size === $eventSize ? 'selected' : '' ?>><?= $size ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button type="submit" class="button primary"><?= esc(lang('Finance.filter')) ?></button>
    </form>
    <table class="studio-grid analysis-event-table" data-stack-records data-grid-widths="17,18,16,16,16,17">
        <thead><tr>
            <?php foreach (['reference','eventParty','method','eventBooked','originalAmount','reportDate'] as $key): ?>
                <th scope="col"><?= esc(lang('Finance.' . $key)) ?></th>
            <?php endforeach ?>
        </tr></thead>
        <tbody>
            <?php foreach ($ledger_rows as $row): ?>
                <?php
                $source = (string) ($row['event_source'] ?? '');
                $sourceLabel = match ($source) {
                    'direct_transaction' => lang('Finance.directTransaction'),
                    'invoice_settlement' => lang('Finance.invoiceSettlement'),
                    'expense_settlement' => lang('Finance.expenseSettlement'),
                    'provider_payout_payment' => lang($row['event_type'] === 'providerRepayment' ? 'Finance.providerRepayment' : 'Finance.providerPayout'),
                    'liquidity_transfer' => lang('Finance.liquidityTransfer'),
                    default => ucfirst(str_replace('_', ' ', $source)),
                };
                $typeLabel = lang('Finance.' . match ($row['event_type']) {
                    'expense' => 'expenseTransaction',
                    'provider_payout_payment' => 'providerPayout',
                    'transfer_in' => 'transferIn',
                    'transfer_out' => 'transferOut',
                    'vendor_refund', 'supplier_refund' => 'vendorRefund',
                    default => $row['event_type'],
                });
                $href = match (true) {
                    empty($canViewFinance) => null,
                    !empty($row['provider_payout_id']) => workflow_context_url('finance/payouts'),
                    $source === 'liquidity_transfer' => workflow_context_url('finance/transfers'),
                    !empty($row['finance_id']) => workflow_context_url('finance/' . (int) $row['finance_id']),
                    default => null,
                };
                $account = $row['liquidity_account'] ?? null;
                $patientLabel = trim(($row['patient_label'] ?? '') . ' ' . ($row['patient_number'] ?? ''));
                $signed = $row['signed_amount_base'] ?? null;
                $original = isset($row['amount_original'])
                    ? ProviderCurrencySummary::native($row['amount_original'], $row['currency'] ?? null) : '—';
                $movement = $row['event_type'] === 'provider_payout_payment' && isset($row['amount_original']) ? '-' . $original
                    : ($signed === null ? lang('Finance.historicalBalanceUnavailable')
                        : ($signed >= 0 ? '+' : '-') . ProviderCurrencySummary::native(abs($signed), $row['base_currency'] ?? null));
                ?>
                <tr<?= $href ? ' data-href="' . esc($href, 'attr') . '"' : '' ?>>
                    <td>
                        <?php if ($href): ?><a dir="auto" href="<?= esc($href, 'attr') ?>"><?= esc($row['reference']) ?></a>
                        <?php else: ?><bdi><?= esc($row['reference']) ?></bdi><?php endif ?>
                        <small><?= esc($sourceLabel) ?><?= $typeLabel !== $sourceLabel ? ' · ' . esc($typeLabel) : '' ?></small>
                    </td>
                    <td>
                        <bdi><?= esc($patientLabel ?: (($row['counterparty'] ?? '') ?: '—')) ?></bdi>
                        <?php if ($patientLabel && !empty($row['counterparty'])): ?><small><bdi><?= esc($row['counterparty']) ?></bdi></small><?php endif ?>
                    </td>
                    <td>
                        <span><?= esc(FinanceDocumentSummary::method($row['payment_method'] ?? null)) ?></span>
                        <?php if ($account): ?><small><?= esc($liquidityLabels[$account] ?? lang('Finance.liquidityAccount.' . $account)) ?></small><?php endif ?>
                    </td>
                    <td><strong><bdi dir="ltr"><?= esc($movement) ?></bdi></strong></td>
                    <td><bdi dir="ltr"><?= esc($original) ?></bdi></td>
                    <td>
                        <bdi dir="ltr"><?= esc($row['report_date'] ?? '—') ?></bdi>
                        <?php if (!empty($row['created_at'])): ?>
                            <small><?= esc(lang('Finance.recordedAt')) ?> <bdi><?= esc(formatDateTime($row['created_at'])) ?></bdi></small>
                        <?php endif ?>
                    </td>
                </tr>
            <?php endforeach ?>
            <?php if (!$ledger_rows): ?>
                <tr><td colspan="6"><?= esc(lang('Finance.noFinancialEventsForPeriod')) ?></td></tr>
            <?php endif ?>
        </tbody>
    </table>
    <?php endif ?>
    <footer class="money-pagination">
        <?php if (($detail ?? '') !== 'billed'): ?>
        <p><?= esc(lang('Finance.cashPageRange', ['shown' => count($ledger_rows), 'total' => $eventCount])) ?></p>
        <?php endif ?>
        <div>
            <?php if ($eventPage > 1): ?>
                <a class="button secondary" href="<?= esc($eventUrl($eventPage - 1), 'attr') ?>"><?= esc(lang('Finance.previous')) ?></a>
            <?php endif; ?>
            <?php if (($detail ?? '') === 'billed' ? $eventCount > $eventSize : $eventPage * $eventSize < $eventCount): ?>
                <a class="button secondary" href="<?= esc($eventUrl($eventPage + 1), 'attr') ?>"><?= esc(lang('Finance.next')) ?></a>
            <?php endif; ?>
        </div>
    </footer>
</section>
