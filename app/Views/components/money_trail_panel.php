<?php
$trail = $money_trail ?? [];
$summary = $trail['summary'] ?? [];
$chargeLines = $trail['charge_lines'] ?? [];
$financeRows = $trail['finance_rows'] ?? [];
$paymentRows = $trail['payment_rows'] ?? [];
$payoutRows = $trail['provider_payouts'] ?? [];
$inventoryRows = $trail['inventory_usage_rows'] ?? [];
$hasRecords = !empty($trail['has_records']);
$isRtl = !empty($is_rtl);
$returnTo = $return_to ?? null;

$moneyLabel = static fn(string $key): string => lang('UI.' . $key);
$formatMoney = static fn($value, $unit): string => \App\Services\ProviderCurrencySummary::native($value, $unit);
$financeType = static function (?string $type): string {
    $type = trim((string) $type);
    if ($type === '') {
        return lang('UI.patientNa');
    }
    $label = lang('Finance.' . $type);
    return $label === 'Finance.' . $type ? ucfirst(str_replace('_', ' ', $type)) : $label;
};
$financeRowAmount = static function (array $row): float {
    return isset($row['total_amount']) ? (float) $row['total_amount'] : (float) ($row['amount'] ?? 0);
};
$providerName = static function (array $row): string {
    $name = trim((string) (($row['provider_first_name'] ?? '') . ' ' . ($row['provider_last_name'] ?? '')));
    if ($name !== '') {
        return $name;
    }
    $snapshot = trim((string) ($row['provider_name_snapshot'] ?? ''));
    return $snapshot !== '' ? $snapshot : lang('UI.moneyTrailProvider');
};
$providerStatusLabel = static function (?string $status): string {
    $status = trim((string) $status);
    if ($status === '') {
        return lang('UI.patientNa');
    }

    $label = lang('Finance.' . $status);
    return $label === 'Finance.' . $status ? ucfirst(str_replace('_', ' ', $status)) : $label;
};
$stats = [];
if ($chargeLines) $stats[$moneyLabel('moneyTrailCapturedWork')] = $summary['captured_charges_display'] ?? '—';
if ($payoutRows) {
    $stats[$moneyLabel('moneyTrailProviderRemaining')] = \App\Services\ProviderCurrencySummary::format(
        $summary['provider_currency_summary'], 'provider_remaining'
    );
}
if ($inventoryRows) {
    $stats[$moneyLabel('moneyTrailInventoryCost')] = \App\Services\FinanceDocumentSummary::totals($inventoryRows, 'total_cost', 'cost_unit');
}
?>
<?php helper('asset');$traceWindow=static fn(int $shown,int $available):string=>lang('Studio.traceWindow',['shown'=>$shown,'available'=>$available]); ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-theme.css') ?>?v=<?= esc(asset_version('assets/css/studio-theme.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-money-trail.css') ?>?v=<?= esc(asset_version('assets/css/studio-money-trail.css')) ?>">
<section class="money-trail" dir="<?= $isRtl?'rtl':'ltr' ?>" aria-label="<?= esc($moneyLabel('moneyTrailTitle'),'attr') ?>"><header><h3><?= esc($moneyLabel('moneyTrailTitle')) ?></h3><p><?= esc($moneyLabel('moneyTrailSubtitle')) ?></p></header>
<?php if ($stats): ?>
    <dl class="trace-summary">
        <?php foreach ($stats as $label => $value): ?>
            <div><dt><?= esc($label) ?></dt><dd><bdi><?= esc($value) ?></bdi></dd></div>
        <?php endforeach ?>
    </dl>
<?php endif ?>
<?php if($payoutRows!==[]): ?><p class="trace-notice"><?= esc(lang('Finance.providerVoidBalanceHelp').' '.lang('Finance.providerCurrencyWarning')) ?></p><?php endif; ?>
<?php if(!$hasRecords): ?><div class="trace-empty"><h4><?= esc($moneyLabel('moneyTrailEmpty')) ?></h4><p><?= esc($moneyLabel('moneyTrailEmptyHint')) ?></p></div><?php else: ?>
<?php if($chargeLines!==[]): ?><section class="trace-group"><h3 class="section-heading"><span><?= esc($moneyLabel('moneyTrailChargeLines')) ?></span><span><?= count($chargeLines) ?></span></h3><div class="trace-group-body"><p class="trace-window"><?= esc($traceWindow(min(6,count($chargeLines)),count($chargeLines))) ?></p><?php if((int)($summary['open_charge_lines']??0)>0): ?><p class="trace-notice"><?= esc(lang('UI.moneyTrailOpenChargeLines',['count'=>(int)$summary['open_charge_lines']])) ?></p><?php endif; ?>
<table data-stack-records class="studio-grid trace-table" data-grid-widths="38,20,22,20" aria-label="<?= esc($moneyLabel('moneyTrailChargeLines'),'attr') ?>"><thead><tr><th scope="col"><?= esc(lang('Studio.traceProcedure')) ?></th><th scope="col"><?= esc(lang('Finance.status')) ?></th><th scope="col"><?= esc(lang('Finance.invoice')) ?></th><th scope="col"><?= esc(lang('Finance.amount')) ?></th></tr></thead><tbody><?php foreach(array_slice($chargeLines,0,6) as $row):$chargeFinanceId=(int)($row['finance_id']??0);$chargeTransactionId=trim((string)($row['transaction_id']??''));$chargeInvoiceHref=$chargeFinanceId>0?workflow_context_url('finance/'.$chargeFinanceId,$returnTo):''; ?><tr><td><?= esc($row['procedure_name']??lang('UI.patientNa')) ?></td><td><?= esc($row['status']??'') ?></td><td><?php if($chargeInvoiceHref!==''): ?><a href="<?= esc($chargeInvoiceHref) ?>"><?= esc($chargeTransactionId!==''?$chargeTransactionId:('#'.$chargeFinanceId)) ?></a><?php else: ?><?= esc(lang('UI.patientNa')) ?><?php endif; ?></td><td dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($row['invoice_price']??$row['net_production_amount']??null,$row['currency']??null)) ?></td></tr><?php endforeach; ?></tbody></table></div></section><?php endif; ?>

<section class="trace-group"><h3 class="section-heading"><span><?= esc($moneyLabel('moneyTrailFinanceRecords')) ?></span><span><?= count($financeRows) ?></span></h3>
    <div class="trace-group-body">
        <p class="trace-window"><?= esc($traceWindow(min(6,count($financeRows)),count($financeRows))) ?></p><?php if($financeRows!==[]): ?>
        <table data-stack-records class="studio-grid trace-table" data-grid-widths="25,27,16,16,16" aria-label="<?= esc($moneyLabel('moneyTrailFinanceRecords'),'attr') ?>">
            <thead><tr><th scope="col"><?= esc(lang('Studio.traceRecord')) ?></th><th scope="col"><?= esc(lang('Finance.description')) ?></th><th scope="col"><?= esc(lang('Finance.total')) ?></th><th scope="col"><?= esc(lang('Finance.totalSettled')) ?></th><th scope="col"><?= esc($moneyLabel('moneyTrailBalanceDue')) ?></th></tr></thead>
            <tbody>
            <?php foreach (array_slice($financeRows, 0, 6) as $row):
                $financeId = (int) ($row['id'] ?? 0);
                $reference = (string) ($row['transaction_id'] ?? ('#' . $financeId));
                $href = $financeId > 0 ? workflow_context_url('finance/' . $financeId, $returnTo) : '#';
                $unit = $row['booked_currency'] ?? null;
                $isInvoice = ($row['transaction_type'] ?? '') === 'invoice';
                $verified = $invoice_positions[$financeId] ?? null;
                $settled = $verified ? $verified['settled'] : ($row['amount_paid'] ?? null);
                $due = $verified ? $verified['due'] : ($row['balance_due'] ?? null);
                if (in_array($financeId, $summary['unverified_finance_ids'] ?? [], true)) {
                    $settled = $due = null;
                }
                $position = is_array($row['correction_position'] ?? null) ? $row['correction_position'] : null;
                $incoming = ($isInvoice && $position && is_numeric($position['incoming_base'] ?? null)) ? (float) $position['incoming_base'] : 0.0;
                $effective = ($isInvoice && $position && is_numeric($position['effective_settlement'] ?? null)) ? (float) $position['effective_settlement'] : null;
                $showEffectiveNote = $isInvoice && is_numeric($due) && is_numeric($settled) && $incoming > 0.0 && $effective !== null;
            ?>
                <tr>
                    <td>
                        <a href="<?= esc($href) ?>"><?= esc($reference) ?></a>
                        <small><?= esc($financeType($row['transaction_type'] ?? '')) ?></small>
                    </td>
                    <td><?= esc($row['description'] ?? $row['service_type'] ?? lang('UI.patientNa')) ?></td>
                    <td dir="ltr"><?= esc($formatMoney($financeRowAmount($row), $unit)) ?></td>
                    <?php foreach ([[$settled, $showEffectiveNote], [$due, false]] as [$amount, $withEffective]): ?>
                        <td>
                            <?php if (!$isInvoice): ?>
                                <?= esc(lang('UI.patientNa')) ?>
                            <?php elseif (!is_numeric($amount)): ?>
                                <?= esc(lang('Finance.historicalBalanceUnavailable')) ?>
                            <?php else: ?>
                                <bdi dir="ltr"><?= esc($formatMoney($amount, $unit)) ?></bdi>
                                <?php if ($withEffective): ?>
                                    <small><?= esc(lang('Finance.settledAfterTransfers')) ?> <bdi dir="ltr"><?= esc($formatMoney($effective, $unit)) ?></bdi></small>
                                <?php endif ?>
                            <?php endif ?>
                        </td>
                    <?php endforeach ?>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>
<?php else: ?><p class="trace-empty"><?= esc($moneyLabel('moneyTrailNoFinanceRecords')) ?></p><?php endif; ?></div></section>
<section class="trace-group"><h3 class="section-heading"><span><?= esc(lang('Studio.traceReceipts')) ?></span><span><?= count($paymentRows) ?></span></h3><div class="trace-group-body"><p class="trace-window"><?= esc($traceWindow(min(4,count($paymentRows)),count($paymentRows))) ?></p><?php if($paymentRows!==[]): ?><table data-stack-records class="studio-grid trace-table" data-grid-widths="23,27,18,16,16" aria-label="<?= esc(lang('Studio.traceReceipts'),'attr') ?>"><thead><tr><th scope="col"><?= esc(lang('Finance.type')) ?></th><th scope="col"><?= esc(lang('Studio.traceRecord')) ?></th><th scope="col"><?= esc(lang('Finance.date')) ?></th><th scope="col"><?= esc(lang('Finance.paymentMethod')) ?></th><th scope="col"><?= esc(lang('Finance.amount')) ?></th></tr></thead><tbody><?php foreach(array_slice($paymentRows,0,4) as $row):
    [$prefix, $label] = \App\Services\FinanceDocumentSummary::receipt($row['type'] ?? 'payment', ($row['transaction_type'] ?? '') === 'expense');
    $pFinanceId = (int) ($row['finance_id'] ?? 0);
    $pRowId = (int) ($row['id'] ?? 0);
    $pIsStandalone = strtolower((string) ($row['transaction_type'] ?? '')) === 'payment';
    $pAnchor = $pIsStandalone ? '#receipt-links' : ($pRowId > 0 ? '#receipt-' . $pRowId : '#payment-history');
    $pHref = $pFinanceId > 0
        ? workflow_context_url('finance/' . $pFinanceId, $returnTo) . $pAnchor
        : '';
    ?><tr><td><?= esc(lang('Finance.' . $label)) ?></td><td><?php if ($pHref !== ''): ?><a href="<?= esc($pHref, 'attr') ?>"><?= esc($row['transaction_id'] ?? ('#' . $pFinanceId)) ?><?php if ($pRowId > 0): ?> <bdi dir="ltr">#<?= $pRowId ?></bdi><?php endif ?></a><?php else: ?><?= esc($row['transaction_id'] ?? '') ?><?php endif ?></td><td><?= !empty($row['payment_date'])?formatDate($row['payment_date']):esc(lang('UI.patientNa')) ?></td><td><?= !empty($row['payment_method']) && in_array($row['type'] ?? '', ['payment','refund','void'], true) ? esc(\App\Services\FinanceDocumentSummary::method($row['payment_method'])):esc(lang('UI.patientNa')) ?></td><td dir="ltr"><?= esc($prefix . $formatMoney($row['amount'] ?? null, $row['booked_unit'] ?? null)) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?></div></section>
<?php if($payoutRows!==[]): ?><section class="trace-group"><h3 class="section-heading"><span><?= esc(lang('Studio.traceProviders')) ?></span><span><?= count($payoutRows) ?></span></h3><div class="trace-group-body"><p class="trace-window"><?= esc($traceWindow(min(4,count($payoutRows)),count($payoutRows))) ?></p><table data-stack-records class="studio-grid trace-table" data-grid-widths="24,14,20,14,14,14" aria-label="<?= esc(lang('Studio.traceProviders'),'attr') ?>"><thead><tr><th scope="col"><?= esc($moneyLabel('moneyTrailProvider')) ?></th><th scope="col"><?= esc(lang('Finance.status')) ?></th><th scope="col"><?= esc(lang('Finance.invoice')) ?></th><th scope="col"><?= esc($moneyLabel('moneyTrailProviderShare')) ?></th><th scope="col"><?= esc($moneyLabel('moneyTrailPaid')) ?></th><th scope="col"><?= esc(lang('Studio.traceRecordedBalance')) ?></th></tr></thead><tbody><?php foreach(array_slice($payoutRows,0,4) as $row):$providerFinanceId=(int)($row['finance_id']??0);$providerTransactionId=trim((string)($row['transaction_id']??''));$providerHref=$providerFinanceId>0?workflow_context_url('finance/'.$providerFinanceId,$returnTo):'';
    if ($providerHref !== '' && !empty($row['id'])) $providerHref .= '#provider-allocation-' . (int) $row['id'];
 ?><tr><td><?= esc($providerName($row)) ?></td><td><?= esc($providerStatusLabel($row['status']??'')) ?></td><td><?php if($providerHref!==''): ?><a href="<?= esc($providerHref) ?>"><?= esc($providerTransactionId!==''?$providerTransactionId:('#'.$providerFinanceId)) ?></a><?php endif; ?></td><td dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($row['provider_share_amount']??0,$row['currency']??null)) ?></td><td dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($row['provider_paid_amount']??0,$row['currency']??null)) ?></td><td dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($row['provider_balance_due']??0,$row['currency']??null)) ?></td></tr><?php endforeach; ?></tbody></table></div></section><?php endif; ?>
<?php if(empty($paymentRows)&&empty($payoutRows)): ?><p class="trace-empty"><?= esc($moneyLabel('moneyTrailNoPaymentsOrProviders')) ?></p><?php endif; ?>
<?php if($inventoryRows!==[]): ?><section class="trace-group"><h3 class="section-heading"><span><?= esc($moneyLabel('moneyTrailInventoryUsage')) ?></span><span><?= count($inventoryRows) ?></span></h3><div class="trace-group-body"><p class="trace-window"><?= esc($traceWindow(min(4,count($inventoryRows)),count($inventoryRows))) ?></p><table data-stack-records class="studio-grid trace-table" data-grid-widths="48,26,26" aria-label="<?= esc($moneyLabel('moneyTrailInventoryUsage'),'attr') ?>"><thead><tr><th scope="col"><?= esc(lang('Studio.traceProcedure')) ?></th><th scope="col"><?= esc(lang('Finance.date')) ?></th><th scope="col"><?= esc(lang('Finance.amount')) ?></th></tr></thead><tbody><?php foreach(array_slice($inventoryRows,0,4) as $row): ?><tr><td><?= esc($row['treatment_name']??$row['treatment_number']??lang('UI.patientNa')) ?></td><td><?= !empty($row['usage_date'])?formatDate($row['usage_date']):esc(lang('UI.patientNa')) ?></td><td dir="ltr"><?= esc($formatMoney($row['total_cost'] ?? null, $row['cost_unit'] ?? null)) ?></td></tr><?php endforeach; ?></tbody></table></div></section><?php endif; ?>
<?php endif; ?></section>
<script>document.addEventListener('DOMContentLoaded',()=>{if(!document.querySelector('script[src*="/studio-grid.js"]')){const grid=document.createElement('script');grid.src=<?= json_encode(base_url('assets/js/studio-grid.js').'?v='.asset_version('assets/js/studio-grid.js'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;document.body.append(grid);}for(const group of document.querySelectorAll('.money-trail details'))group.addEventListener('toggle',()=>window.dispatchEvent(new Event('resize')));for(const table of document.querySelectorAll('.money-trail table'))for(const row of table.tBodies[0]?.rows||[]){const link=row.querySelector('a[href]');if(!link||link.getAttribute('href')==='#')continue;row.dataset.traceHref=link.href;row.tabIndex=0;row.addEventListener('click',event=>{if(event.target.closest('a,button,input,select,textarea')||getSelection()?.toString())return;if(event.ctrlKey||event.metaKey||event.shiftKey){window.open(link.href,'_blank','noopener');return;}link.click();});row.addEventListener('keydown',event=>{if(event.target===row&&['Enter',' '].includes(event.key)){event.preventDefault();link.click();}});}},{once:true});</script>
