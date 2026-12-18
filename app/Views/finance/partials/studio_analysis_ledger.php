<?php
$analysisRows=[];
foreach($ledger_rows??[] as $row){
$sourceLabel = match ((string) ($row['event_source'] ?? '')) {
                                    'direct_transaction' => lang('Finance.directTransaction'),
                                    'invoice_settlement' => lang('Finance.invoiceSettlement'),
                                    'expense_settlement' => lang('Finance.expenseSettlement'),
                                    'provider_payout_payment' => lang('Finance.providerPayout'),
                                    'liquidity_transfer' => lang('Finance.liquidityTransfer'),
                                    default => ucfirst(str_replace('_', ' ', (string) ($row['event_source'] ?? ''))),
                                };
                                $typeLabel = match ((string) ($row['event_type'] ?? '')) {
                                    'payment' => lang('Finance.payment'),
                                    'refund' => lang('Finance.refund'),
                                    'void' => lang('Finance.void'),
                                    'expense' => lang('Finance.expenseTransaction'),
                                    'provider_payout_payment' => lang('Finance.providerPayout'),
                                    'transfer_in' => lang('Finance.transferIn'),
                                    'transfer_out' => lang('Finance.transferOut'),
                                    'vendor_refund', 'supplier_refund' => lang('Finance.vendorRefund'),
                                    'adjustment' => lang('Finance.adjustment'),
                                    default => ucfirst(str_replace('_', ' ', (string) ($row['event_type'] ?? ''))),
                                };
                                $paymentMethodKey = (string) ($row['payment_method'] ?? '');
                                $paymentMethodLabel = '-';
                                if ($paymentMethodKey !== '') {
                                    $candidate = lang('Finance.' . $paymentMethodKey);
                                    $paymentMethodLabel = $candidate !== 'Finance.' . $paymentMethodKey ? $candidate : ucfirst(str_replace('_', ' ', $paymentMethodKey));
                                }
                                $liquidityAccountLabel = '-';
                                if (!empty($row['liquidity_account'])) {
                                    $candidate = $liquidityLabels[$row['liquidity_account']] ?? lang('Finance.liquidityAccount.' . $row['liquidity_account']);
                                    $liquidityAccountLabel = is_string($candidate) ? $candidate : (string) $row['liquidity_account'];
                                }
                                $signed = $row['signed_amount_base'] ?? null;
                                $rowHref = match (true) {
                                    !empty($row['provider_payout_id']) => workflow_context_url('finance/payouts'),
                                    (string) ($row['event_source'] ?? '') === 'liquidity_transfer' => workflow_context_url('finance/transfers'),
                                    !empty($row['finance_id']) => workflow_context_url('finance/' . (int) $row['finance_id']),
                                    default => null,
                                };

$analysisRows[]=['href'=>$rowHref,'values'=>[(string)($row['report_date']??'—'),$sourceLabel,$typeLabel,(string)($row['reference']??'—'),trim(($row['patient_label']??'').' '.($row['patient_number']??''))?:'—',(string)($row['counterparty']??'—'),$paymentMethodLabel,$liquidityAccountLabel,!empty($row['created_at'])?formatDateTime($row['created_at']):'—',isset($row['amount_original'])?$row['currency'].' '.number_format((float)$row['amount_original'],2):'—',($row['event_source']??'')==='provider_payout_payment'?'-'.\App\Services\ProviderCurrencySummary::native($row['amount_original'],$row['currency']):($signed === null ? lang('Finance.historicalBalanceUnavailable') : ($signed>=0?'+':'-').formatCurrency(abs($signed)))]];
}
?>
<?php
$eventQuery = $event_query ?? '';
$eventDirection = $event_direction ?? '';
$eventCount = $event_count ?? count($analysisRows);
$eventPage = $event_page ?? 1;
$eventSize = $event_size ?? 100;
$eventUrl = static fn(int $page): string => base_url('finance/reports?' . http_build_query([
    'start_date' => $start_date, 'end_date' => $end_date,
    'event_q' => $eventQuery, 'event_direction' => $eventDirection, 'event_page' => $page, 'event_size' => $eventSize,
])) . '#analysis-events';
?>
<section class="record-panel analysis-ledger">
    <header class="analysis-section-heading">
        <div><h2><?= esc(lang('Finance.externalCashEvents')) ?></h2><p><?= esc(lang('Studio.analysisLedgerHelp')) ?></p></div>
        <span><?= (int) $eventCount ?> <?= esc(lang('Finance.externalCashEvents')) ?></span>
    </header>
    <form class="analysis-event-tools" method="get" action="<?= esc(base_url('finance/reports') . '#analysis-events', 'attr') ?>">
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
    <table class="studio-grid analysis-event-table" data-grid-widths="10,12,10,12,16,16,10,12,14,12,14">
        <thead><tr>
            <?php foreach (['reportDate','source','type','reference','patient','counterparty','method','liquidityAccount','recordedAt','original'] as $key): ?>
                <th scope="col"><?= esc(lang('Finance.' . $key)) ?></th>
            <?php endforeach; ?>
            <th scope="col"><?= esc(lang('Studio.analysisMovementAmount')) ?></th>
        </tr></thead>
        <tbody>
            <?php foreach ($analysisRows as $record): ?>
                <tr <?= $record['href'] ? 'data-href="' . esc($record['href'], 'attr') . '"' : '' ?>>
                    <?php foreach ($record['values'] as $index => $value): ?>
                        <td><?php if ($index === 3 && $record['href']): ?>
                            <a href="<?= esc($record['href'], 'attr') ?>"><?= esc($value) ?></a>
                        <?php else: ?>
                            <span><?= esc($value) ?></span>
                        <?php endif; ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            <?php if (!$analysisRows): ?>
                <tr><td colspan="11"><?= esc(lang('Finance.noFinancialEventsForPeriod')) ?></td></tr>
            <?php endif; ?>
        </tbody>
    </table>
    <footer class="money-pagination">
        <p><?= esc(lang('Finance.cashPageRange', ['shown' => count($analysisRows), 'total' => $eventCount])) ?></p>
        <div>
            <?php if ($eventPage > 1): ?>
                <a class="button secondary" href="<?= esc($eventUrl($eventPage - 1), 'attr') ?>"><?= esc(lang('Finance.previous')) ?></a>
            <?php endif; ?>
            <?php if ($eventPage * $eventSize < $eventCount): ?>
                <a class="button secondary" href="<?= esc($eventUrl($eventPage + 1), 'attr') ?>"><?= esc(lang('Finance.next')) ?></a>
            <?php endif; ?>
        </div>
    </footer>
</section>
