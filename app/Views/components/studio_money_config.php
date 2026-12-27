<?php
if (defined('APPPATH') && function_exists('session') && isset($this) && method_exists($this, 'getData')) {
    include APPPATH . 'Views/layouts/partials/view_permissions.php';
} elseif (!is_callable($v4Can ?? null)) {
    $v4Can = static fn(string $module, string $action): bool => (bool) has_permission($module, $action);
}
$moneyView = $v4Can('finance', 'view');
$moneyExport = in_array($moneyMode, ['ledger', 'payables'], true)
    && $moneyView && ($can_export_finance ?? null) === true && $v4Can('finance', 'export');
$moneyBills = null;
if ($moneyMode === 'payables') {
    // The local list and payment drawer do not need supplier contact records.
    $billFields = array_flip([
        'id', 'transaction_id', 'supplier_id', 'supplier_name', 'counterparty_name', 'expense_category',
        'balance_due', 'due_date', 'transaction_date', 'days_past_due', 'payment_status',
        'can_record_payment', 'description',
    ]);
    $moneyBills = array_map(static function (array $row) use ($billFields): array {
        $bill = array_intersect_key($row, $billFields);
        $hasUnit = array_key_exists('booked_currency', $row);
        $bill['total_formatted'] = $hasUnit
            ? \App\Services\ProviderCurrencySummary::native($row['total_amount'] ?? null, $row['booked_currency'] ?? null)
            : formatCurrency((float) ($row['total_amount'] ?? 0));
        $bill['balance_formatted'] = $hasUnit
            ? \App\Services\ProviderCurrencySummary::native($row['balance_due'] ?? null, $row['booked_currency'] ?? null)
            : formatCurrency((float) ($row['balance_due'] ?? 0));
        if (array_key_exists('amount_paid', $row)) {
            $bill['paid_formatted'] = $hasUnit
                ? \App\Services\ProviderCurrencySummary::native($row['amount_paid'] ?? null, $row['booked_currency'] ?? null)
                : formatCurrency((float) $row['amount_paid']);
        }
        return $bill;
    }, $moneyView ? ($rows ?? []) : []);
}
$moneyConfig=['mode'=>$moneyMode,'dataUrl'=>base_url($moneyMode==='ledger'?'finance/getFinancesData':($moneyMode==='partners'?'providers/data':'finance/payouts/data')),'base'=>base_url('finance'),'statsUrl'=>$moneyMode === 'partners' ? base_url('providers/stats') : null,'supplierUrl'=>base_url('inventory/suppliers/quick-create'),
    'ledgerReturn' => $ledger_return ?? null,
    'localRows' => $moneyBills,
    'currencyUnknown' => lang('Finance.providerCurrencyUnknown'),
    'permissions' => [
        'view' => $moneyView,
        'edit' => empty($historical_date) && $v4Can('finance', 'edit')
            && ($moneyMode !== 'payouts' || !empty($canEditTeamFinance)),
        'delete' => $v4Can('finance', 'delete'),
        'export' => $moneyExport,
    ],
    'labels'=>['previousResults'=>lang('Studio.previousResults'),'denied'=>lang('Studio.requestDenied'),'loading'=>lang('Studio.loadingList'),'failed'=>lang('Studio.listFailed'),'empty'=>lang($moneyMode==='partners'?'Studio.partnerEmpty':'Studio.ledgerEmpty'),'showing'=>lang('Finance.showing'),'of'=>lang('Finance.of'),'open'=>lang('Studio.openRecord'),'review'=>lang('Studio.reviewRecord'),'edit'=>lang('Finance.editTransaction'),'delete'=>lang('Studio.delete'),'invoice'=>lang('Finance.invoice'),'confirmDelete'=>lang('Finance.confirmDeleteTransaction'),'statsFailed'=>lang('Studio.statsUnavailable'),'paid'=>lang('Studio.paidInHistory'),'due'=>lang('Studio.amountOwedNow'),'gross'=>lang('Studio.originalGross'),'transactionBasis'=>lang('Finance.transactionBasis'),'clinicUser'=>lang('Finance.clinicUser'),'guestProvider'=>lang('Finance.guestProvider'),'paymentHistory'=>lang('Finance.paymentHistory'),'share'=>lang('Finance.providerShareTotal'),'clinicShare'=>lang('Finance.clinicShareTotal'),'amount'=>lang('Finance.amount'),'type'=>lang('Finance.type'),'reference'=>lang('Finance.transactionId'),'patient'=>lang('Finance.patient'),'provider'=>lang('Finance.provider'),'date'=>lang('Studio.ledgerDate'),'status'=>lang('Finance.status'),'supplier'=>lang('Finance.vendor'),'payee'=>lang('Finance.payeeVendor'),'staffPayee'=>lang('Finance.staffPayeeRequired'),'salary'=>lang('Finance.expenseCategory.salaries'),'dueDate'=>lang('Finance.dueDate'),'category'=>lang('Finance.expenseCategoryRequired'),'age'=>lang('Finance.daysPastDue'),'contact'=>lang('Provider.colContact'),'activity'=>lang('Provider.colStats'),'payment'=>lang('Finance.recordPaymentFromLedger'),'maximum'=>lang('Finance.maximumPayable'),'markPaid'=>lang('Finance.recordRemainingCash'),'cashConfirm'=>lang('Studio.payoutCashConfirmation',['amount'=>'{amount}']),'voidHelp'=>lang('Finance.providerVoidBalanceHelp'),'voidTitle'=>lang('Studio.payoutVoidTitle'),'currencyHelp'=>lang('Finance.providerCurrencyWarning'),'supplierFail'=>lang('Provider.failedToCreate'),'noContact'=>lang('Provider.noContact')],'types'=>[],'statuses'=>[]];
$moneyConfig['access'] = [
    'session' => lang('Studio.commandSession'),
    'disabled' => lang('Studio.commandAccountDisabled'),
    'context' => lang('Studio.contextChanged'),
    'forbidden' => lang('Studio.commandForbidden'),
];
$moneyConfig['labels']['reload'] = lang('ActivityLog.refresh');
foreach (['recordsTimeout', 'totalsTimeout', 'retainedResults'] as $key) {
    $moneyConfig['labels'][$key] = lang('Studio.' . $key);
}
if ($moneyMode === 'partners') {
    $moneyConfig['labels']['supplierUnconfirmed'] = lang('Inventory.supplierUnconfirmed');
    $moneyConfig['labels']['statsFailed'] = lang('Studio.partnerStatsFailed');
    $moneyConfig['labels']['guestGroupHelp'] = lang('Provider.guestGroupHelp');
    $moneyConfig['labels']['payouts'] = lang('Provider.viewPayouts');
}
if ($moneyMode === 'payouts') {
    $moneyConfig['reviewScope'] = $reviewScope ?? null;
    $moneyConfig['reviews'] = $moneyConfig['permissions']['edit'] ? ($outstandingReviews ?? []) : [];
    foreach (['reviewed', 'reviewFailed', 'prepareFailed', 'reviewAllocation'] as $key) {
        $moneyConfig['labels'][$key] = lang('Studio.' . $key);
    }
}
$moneyConfig['labels']['previousPaid']=lang('Studio.previousPaid');
$moneyConfig['labels']['previousUnconfirmed']=lang('Studio.previousUnconfirmed');
$moneyConfig['labels']['originalAmount']=lang('Finance.originalAmount');
$moneyConfig['labels']['linkedRefund']=lang('Finance.linkedRefund');
$moneyConfig['labels']['linkedVoid']=lang('Finance.linkedVoid');
$moneyConfig['labels']['netReceived']=lang('ReceiptLink.netBacked');
$moneyConfig['labels']['correctPayment']=lang('ReceiptLink.correct');
$moneyConfig['labels']['editDetailsOnly']=lang('ReceiptLink.editDetailsOnly');
$moneyConfig['labels']['internalNote']=lang('Finance.internalNote');
foreach(['payment'=>'payment','invoice'=>'invoice','refund'=>'refund','adjustment'=>'adjustment','expense'=>'expenseTransaction'] as $key=>$label)$moneyConfig['types'][$key]=lang('Finance.'.$label);
foreach(['paid','pending','partial','overdue','cancelled','unpaid','void'] as $key)$moneyConfig['statuses'][$key]=lang('Finance.'.$key);
$moneyConfig['statuses']['partially_refunded']=lang('ReceiptLink.partiallyRefunded');
$moneyConfig['statuses']['refunded']=lang('ReceiptLink.fullyRefunded');
$moneyConfig['statuses']['unknown']=lang('Finance.historicalBalanceUnavailable');
$moneyConfig['expenseCategories']=[];foreach(array_unique(array_filter(array_column($moneyBills??[],'expense_category'))) as $category){$key='Finance.expenseCategory.'.$category;$label=lang($key);if($label!==$key)$moneyConfig['expenseCategories'][$category]=$label;}
if ($moneyMode === 'ledger') {
    $moneyConfig['labels']['financeUnconfirmed'] = lang('Studio.financeUnconfirmed');
}
if ($moneyMode === 'ledger' && $moneyView && !empty($teamEarnings)) {
    $moneyConfig['statsUrl'] = base_url('finance/stats?' . http_build_query([
        'start_date' => $overview_start ?? date('Y-m-01'),
        'end_date' => $overview_end ?? date('Y-m-d'),
    ]));
}
$moneyConfig['detailsLabel']=lang('Finance.transactionDetails');
$moneyConfig['permissions']['supplier']=$v4Can('inventory','view');
?>
<script type="application/json" id="money-workspace-config"><?= json_encode($moneyConfig,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script>
<?php if ($moneyMode === 'ledger' && $moneyView): ?>
<template id="money-invoice-print"><?= view('components/clinical_print', ['printPath' => 'finance/0/invoice']) ?></template>
<?php endif ?>
