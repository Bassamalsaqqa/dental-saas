<?php
$trail = $money_trail ?? [];
$summary = $trail['summary'] ?? [];
$providerSummary = $summary['provider_currency_summary'] ?? null;
$providerRemainingDisplay = is_array($providerSummary) && is_array($providerSummary['currency_buckets'] ?? null)
    ? \App\Services\ProviderCurrencySummary::format($providerSummary, 'provider_remaining')
    : lang('Finance.providerCurrencyUnavailable');
$chargeLines = $trail['charge_lines'] ?? [];
$financeRows = $trail['finance_rows'] ?? [];
$paymentRows = $trail['payment_rows'] ?? [];
$payoutRows = $trail['provider_payouts'] ?? [];
$inventoryRows = $trail['inventory_usage_rows'] ?? [];
$hasRecords = !empty($trail['has_records']);
$isRtl = !empty($is_rtl);
$returnTo = $return_to ?? null;

$moneyLabel = static fn(string $key): string => lang('UI.' . $key);
$formatNative = static fn($value, $unit): string => \App\Services\ProviderCurrencySummary::native($value, $unit);
$displaySummary = static function (string $key) use ($summary, $providerRemainingDisplay): string {
    if ($key === 'provider_remaining') {
        return $providerRemainingDisplay;
    }
    if (isset($summary[$key . '_display']) && is_string($summary[$key . '_display']) && $summary[$key . '_display'] !== '') {
        return $summary[$key . '_display'];
    }
    if (!array_key_exists($key, $summary)) {
        return '—';
    }
    if ($summary[$key] === null) {
        return lang('Finance.providerCurrencyUnavailable');
    }
    return \App\Services\ProviderCurrencySummary::native($summary[$key], null);
};
$hasDisplayTotal = static function (string $key) use ($summary): bool {
    if (isset($summary[$key . '_display']) && is_string($summary[$key . '_display']) && $summary[$key . '_display'] !== '' && $summary[$key . '_display'] !== '—') {
        return true;
    }
    return is_numeric($summary[$key] ?? null) && (float) $summary[$key] > 0.009;
};
$financeType = static function (?string $type): string {
    $type = trim((string) $type);
    if ($type === '') {
        return lang('UI.patientNa');
    }
    $label = lang('Finance.' . $type);
    return $label === 'Finance.' . $type ? ucfirst(str_replace('_', ' ', $type)) : $label;
};
$financeRowAmount = static function (array $row): ?float {
    if (array_key_exists('total_amount', $row) && $row['total_amount'] !== null && $row['total_amount'] !== '') {
        return is_numeric($row['total_amount']) && is_finite((float) $row['total_amount']) ? (float) $row['total_amount'] : null;
    }
    return isset($row['amount']) && is_numeric($row['amount']) && is_finite((float) $row['amount']) ? (float) $row['amount'] : null;
};
$paymentVerb = static function (?string $type): string {
    $type = trim((string) $type);
    if ($type === '') {
        return lang('UI.patientNa');
    }
    $label = lang('Finance.' . $type);
    return $label === 'Finance.' . $type ? ucfirst(str_replace('_', ' ', $type)) : $label;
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
// Inspect payment evidence without computing competing cash totals.
$invoiceEvidence = [];
$trailHasVerifiedPayment = false;
$trailHasNonCashOrReversal = $hasDisplayTotal('refunded') || !empty($summary['currency_mismatch']);
foreach ($paymentRows as $paymentRow) {
    $rawAmount = $paymentRow['amount'] ?? null;
    if (!is_numeric($rawAmount) || !is_finite((float) $rawAmount) || (float) $rawAmount <= 0.009) {
        continue;
    }
    $fid = (int) ($paymentRow['finance_id'] ?? 0);
    $rowType = strtolower(trim((string) ($paymentRow['type'] ?? '')));
    $invoiceEvidence[$fid] ??= ['payment' => false, 'other' => false];
    if ($rowType === 'payment') {
        $invoiceEvidence[$fid]['payment'] = true;
        $trailHasVerifiedPayment = true;
    } else {
        $invoiceEvidence[$fid]['other'] = true;
        $trailHasNonCashOrReversal = true;
    }
}
foreach ($financeRows as $financeRow) {
    $fType = strtolower(trim((string) ($financeRow['transaction_type'] ?? '')));
    $fAmount = $financeRowAmount($financeRow);
    if ($fAmount === null || $fAmount <= 0.009) {
        continue;
    }
    if ($fType === 'payment') {
        $trailHasVerifiedPayment = true;
    } elseif (in_array($fType, ['adjustment', 'refund', 'void'], true)) {
        $trailHasNonCashOrReversal = true;
    }
}
$hasNetSettled = array_key_exists('net_settled', $summary) || isset($summary['net_settled_display']);
$settledStatKey = $hasNetSettled ? 'net_settled' : 'paid';
$paidSummaryLabel = ($trailHasVerifiedPayment && !$trailHasNonCashOrReversal)
    ? $moneyLabel('moneyTrailPaid')
    : lang('Finance.totalSettled');
$mismatchedFinanceIds = array_map('intval', $summary['mismatched_finance_ids'] ?? []);
$unverifiedFinanceIds = array_values(array_unique(array_merge(
    $mismatchedFinanceIds,
    array_map('intval', $summary['unverified_finance_ids'] ?? [])
)));
$balanceNeedsAttention = !empty($summary['has_positive_invoice_balance'])
    || !empty($summary['has_unverified_invoice_balance'])
    || (is_numeric($summary['balance_due'] ?? null) && (float) $summary['balance_due'] > 0.009)
    || (!array_key_exists('has_unverified_invoice_balance', $summary) && ($summary['balance_due'] ?? 0) === null && $hasDisplayTotal('balance_due'));
$showAllocation = $hasDisplayTotal('receipt_applied');
$showIncoming = !$showAllocation && $hasDisplayTotal('credit_applied_in');
$settlementStats = [];
if ($showAllocation || $showIncoming) {
    if ($hasDisplayTotal('cash_received')) {
        $settlementStats[] = ['key' => 'cash_received', 'label' => $moneyLabel('moneyTrailReceived'), 'tone' => 'emerald'];
    }
    if ($hasDisplayTotal('direct_settlement')) {
        $settlementStats[] = ['key' => 'direct_settlement', 'label' => $moneyLabel('moneyTrailDirectSettlement'), 'tone' => 'emerald'];
    }
    if ($showAllocation) {
        $settlementStats[] = ['key' => 'receipt_applied', 'label' => $moneyLabel('moneyTrailApplied'), 'tone' => 'sky'];
        $settlementStats[] = ['key' => 'receipt_unapplied', 'label' => $moneyLabel('moneyTrailUnapplied'), 'tone' => 'slate'];
    } else {
        $settlementStats[] = ['key' => 'credit_applied_in', 'label' => lang('Finance.creditAppliedHere'), 'tone' => 'sky'];
    }
} else {
    $settlementStats[] = ['key' => $settledStatKey, 'label' => $paidSummaryLabel, 'tone' => 'emerald'];
}
$stats = [
    ['key' => 'captured_charges', 'label' => $moneyLabel('moneyTrailCapturedWork'), 'tone' => 'indigo'],
    ['key' => 'charged', 'label' => $moneyLabel('moneyTrailCharged'), 'tone' => 'slate'],
    ...$settlementStats,
    ['key' => 'balance_due', 'label' => $moneyLabel('moneyTrailBalanceDue'), 'tone' => ($balanceNeedsAttention ? 'amber' : 'sky')],
    ['key' => 'provider_remaining', 'label' => $moneyLabel('moneyTrailProviderRemaining'), 'tone' => ((float) ($summary['provider_remaining'] ?? 0) > 0.009 ? 'violet' : 'slate')],
];
if (!$showAllocation && !$showIncoming && $hasDisplayTotal('cash_received')
    && ($hasDisplayTotal('refunded') || $hasDisplayTotal('noncash_adjustments'))) {
    $stats[] = ['key' => 'cash_received', 'label' => lang('Finance.grossCollected'), 'tone' => 'slate'];
}
if ($hasDisplayTotal('noncash_adjustments')) {
    $stats[] = ['key' => 'noncash_adjustments', 'label' => lang('Finance.noncashWriteOff'), 'tone' => 'slate'];
}
if ($hasDisplayTotal('refunded')) {
    $stats[] = ['key' => 'refunded', 'label' => lang('Finance.refund') . ' / ' . lang('Finance.void'), 'tone' => 'rose'];
}
if ($hasDisplayTotal('inventory_cost') || $inventoryRows !== []) {
    $stats[] = ['key' => 'inventory_cost', 'label' => $moneyLabel('moneyTrailInventoryCost'), 'tone' => 'rose'];
}
$showCurrencyNotice = $payoutRows !== [] || !empty($summary['currency_mismatch']);
?>
<section class="record-panel clinical-money-trail"><header class="clinical-panel-heading"><div><h2><?= esc($moneyLabel('moneyTrailTitle')) ?></h2><p><?= esc($moneyLabel('moneyTrailSubtitle')) ?></p></div><?php if(!empty($patient_id)&&has_permission('finance','view')&&has_permission('patients','view')): ?><a class="button secondary" href="<?= esc(workflow_context_url('patient/'.(int)$patient_id.'?tab=finances',$returnTo),'attr') ?>"><?= esc(lang('UI.menuFinance')) ?></a><?php endif; ?></header><dl class="workspace-counts clinical-money-counts"><?php foreach($stats as $stat): ?><div><dt><?= esc($stat['label']) ?></dt><dd><bdi dir="ltr"><?= esc($displaySummary($stat['key'])) ?></bdi></dd></div><?php endforeach; ?></dl><?php if($showCurrencyNotice): ?><p class="clinical-money-help"><?= esc(($payoutRows!==[] ? lang('Finance.providerVoidBalanceHelp').' ' : '').lang('Finance.providerCurrencyWarning')) ?></p><?php endif; ?>
<?php if(!$hasRecords): ?><p class="clinical-empty"><?= esc($moneyLabel('moneyTrailEmpty')) ?></p><p class="clinical-money-help"><?= esc($moneyLabel('moneyTrailEmptyHint')) ?></p><?php else: ?>
<?php foreach([['moneyTrailChargeLines',$chargeLines,6,'charges'],['moneyTrailFinanceRecords',$financeRows,6,'finance'],['moneyTrailPaymentsAndProviders',$paymentRows,4,'payments'],['moneyTrailProvider',$payoutRows,4,'providers'],['moneyTrailInventoryUsage',$inventoryRows,4,'inventory']] as [$title,$entries,$window,$kind]):if(!$entries)continue; ?>
<section class="clinical-trail-group"><header class="clinical-panel-heading"><h3><?= esc($moneyLabel($title)) ?></h3><span><?= esc(lang('Studio.loadedWindow',['shown'=>min($window,count($entries)),'count'=>count($entries)])) ?></span></header>
<?php if($kind==='providers'): ?><div class="clinical-provider-rows"><?php foreach(array_slice($entries,0,$window) as $row): ?><article><header><strong><?= esc($providerName($row)) ?></strong><span class="clinical-record-status"><?= esc($providerStatusLabel($row['status']??'')) ?></span></header><dl class="settings-summary"><?php foreach(['provider_share_amount'=>'moneyTrailProviderShare','provider_paid_amount'=>'moneyTrailPaid','provider_balance_due'=>'moneyTrailProviderRemaining'] as $key=>$label):$amount=$key==='provider_balance_due'?\App\Services\ProviderCurrencySummary::outstanding($row):($row[$key]??0); ?><div><dt><?= esc($moneyLabel($label)) ?></dt><dd><bdi dir="ltr"><?= esc($formatNative($amount,$row['currency']??null)) ?></bdi></dd></div><?php endforeach; ?></dl><?php if((int)($row['finance_id']??0)>0): ?><a class="button secondary" href="<?= esc(workflow_context_url('finance/'.(int)$row['finance_id'],$returnTo),'attr') ?>"><?= esc(lang('Finance.invoice').' '.($row['transaction_id']??('#'.$row['finance_id']))) ?></a><?php endif; ?></article><?php endforeach; ?></div>
<?php else: ?><table data-stack-records class="studio-grid clinical-trail-table" data-grid-widths="32,28,22,18"><thead><tr><?php foreach(['Studio.recordId','Studio.details','Studio.status','Finance.amount'] as $label): ?><th scope="col"><?= esc(lang($label)) ?></th><?php endforeach; ?></tr></thead><tbody><?php foreach(array_slice($entries,0,$window) as $row): ?><tr>
<?php if($kind==='charges'):$financeId=(int)($row['finance_id']??0); ?><td><strong><?= esc($row['procedure_name']??lang('UI.patientNa')) ?></strong></td><td><?php if($financeId>0): ?><a href="<?= esc(workflow_context_url('finance/'.$financeId,$returnTo),'attr') ?>"><?= esc(lang('Finance.invoice').' '.(($row['transaction_id']??'')?:'#'.$financeId)) ?></a><?php endif; ?></td><td><?= esc($row['status']??'') ?></td><td><bdi dir="ltr"><?= esc($formatNative($row['invoice_price']??$row['net_production_amount']??null,$row['currency']??null)) ?></bdi></td>
<?php elseif($kind==='finance'):
    $financeId = (int) ($row['id'] ?? 0);
    $unit = $row['booked_currency'] ?? null;
    $ev = $invoiceEvidence[$financeId] ?? ['payment'=>false, 'other'=>false];
    $unverified = in_array($financeId, $unverifiedFinanceIds, true);
    $unavailable = in_array($financeId, $mismatchedFinanceIds, true)
        ? lang('Finance.providerCurrencyUnavailable') : lang('Finance.historicalBalanceUnavailable');
    $invPaidLabel = $ev['payment'] && !$ev['other'] && !$unverified ? $moneyLabel('moneyTrailPaid') : lang('Finance.totalSettled');
    $rawInvPaid = $row['amount_paid'] ?? null;
    $rawInvDue = $row['balance_due'] ?? null;
    $paidKnown = !$unverified && is_numeric($rawInvPaid) && is_finite((float) $rawInvPaid);
    $dueKnown = !$unverified && is_numeric($rawInvDue) && is_finite((float) $rawInvDue);
    $invPaidDisplay = $paidKnown ? $formatNative(max(0, (float) $rawInvPaid), $unit) : $unavailable;
    $invDueDisplay = $dueKnown ? $formatNative(max(0, (float) $rawInvDue), $unit) : $unavailable;
    $invPos = $row['correction_position'] ?? [];
    $invIncoming = is_numeric($invPos['incoming_base'] ?? null) ? (float) $invPos['incoming_base'] : 0.0;
    $invEffective = $paidKnown && $dueKnown && is_numeric($invPos['effective_settlement'] ?? null)
        ? (float) $invPos['effective_settlement'] : null;
    if ($invIncoming > 0 && $invEffective !== null) {
        $invPaidLabel = $moneyLabel('moneyTrailDirectSettlement');
    }
    $invTotal=$financeRowAmount($row);$invTotalDisplay=$invTotal===null?lang('Finance.providerCurrencyUnavailable'):$formatNative($invTotal,$unit);$recTrailStatus=($row['transaction_type']??'')==='payment'?\App\Services\StandaloneReceiptProjection::status($row,$unit):null;$recTrailSr=is_array($row['standalone_receipt']??null)?$row['standalone_receipt']:null; ?><td><?php if($financeId>0): ?><a href="<?= esc(workflow_context_url('finance/'.$financeId,$returnTo),'attr') ?>"><?= esc($row['transaction_id']??('#'.$financeId)) ?></a><?php endif; ?><small><?= esc($financeType($row['transaction_type']??'')) ?></small></td><td><?= esc($row['description']??$row['service_type']??lang('UI.patientNa')) ?></td><td><?php if(($row['transaction_type']??'')==='invoice'): ?><span><?= esc($invPaidLabel) ?> <bdi dir="ltr"><?= esc($invPaidDisplay) ?></bdi></span><?php if($invIncoming>0.0&&$invEffective!==null): ?><small><?= esc(lang('Finance.settledAfterTransfers')) ?> <bdi dir="ltr"><?= esc($formatNative($invEffective,$unit)) ?></bdi></small><?php endif; ?><small><?= esc($moneyLabel('moneyTrailBalanceDue')) ?> <bdi dir="ltr"><?= esc($invDueDisplay) ?></bdi></small><?php elseif($recTrailStatus!==null): ?><span><?= esc($recTrailStatus['effective']?lang($recTrailStatus['label_key']):$providerStatusLabel($row['payment_status']??'')) ?></span><?php if(!$recTrailStatus['unknown']&&$recTrailSr!==null&&isset($recTrailSr['allocated_base'])&&is_numeric($recTrailSr['allocated_base'])&&(float)$recTrailSr['allocated_base']>0): ?><small><?= esc(lang('ReceiptLink.alreadyLinked')) ?> <bdi dir="ltr"><?= esc($formatNative($recTrailSr['allocated_base'],$recTrailSr['currency']??$unit)) ?></bdi></small><?php if(isset($recTrailSr['available_base'])&&is_numeric($recTrailSr['available_base'])): ?><small><?= esc(lang('ReceiptLink.recordedRemainder')) ?> <bdi dir="ltr"><?= esc($formatNative($recTrailSr['available_base'],$recTrailSr['currency']??$unit)) ?></bdi></small><?php endif; ?><?php endif; ?><?php else: ?><?= esc($providerStatusLabel($row['payment_status']??'')) ?><?php endif; ?></td><td><bdi dir="ltr"><?= esc($invTotalDisplay) ?></bdi></td>
<?php elseif($kind==='payments'): ?><td><?= esc(($row['type']??'')==='adjustment'?lang('Finance.noncashWriteOff'):$financeType($row['type']??'')) ?><small><?= esc($row['transaction_id']??'') ?></small></td><td><?= !empty($row['payment_date'])?esc(formatDate($row['payment_date'])):esc(lang('UI.patientNa')) ?></td><td><?= esc(in_array($row['type']??'', ['payment','refund','void'], true)?$paymentVerb($row['payment_method']??''):'—') ?></td><td><?php if(!empty($row['fx_unverified'])): ?><?= esc(lang('Finance.providerCurrencyUnavailable')) ?><?php if(is_numeric($row['amount_original']??null)&&\App\Services\ProviderCurrencySummary::currency($row['currency']??null)!=='UNKNOWN'): ?><small><bdi dir="ltr"><?= esc($formatNative($row['amount_original'],$row['currency'])) ?></bdi></small><?php endif; ?><?php else: ?><bdi dir="ltr"><?= is_numeric($row['amount']??null)&&is_finite((float)$row['amount'])?esc($formatNative($row['amount'],$row['booked_unit']??null)):esc(lang('UI.patientNa')) ?></bdi><?php endif; ?></td>
<?php else: ?><td><?= esc($row['treatment_name']??$row['treatment_number']??lang('UI.patientNa')) ?></td><td><?= !empty($row['usage_date'])?esc(formatDate($row['usage_date'])):esc(lang('UI.patientNa')) ?></td><td><?= esc($row['notes']??'') ?></td><td><bdi dir="ltr"><?= esc($formatNative($row['total_cost']??null,$row['cost_unit']??null)) ?></bdi></td><?php endif; ?></tr><?php endforeach; ?></tbody></table><?php endif; ?></section><?php endforeach; ?>
<?php endif; ?></section>
