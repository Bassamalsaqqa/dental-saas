<?php helper('asset');include APPPATH.'Views/layouts/partials/studio_icons.php';$moneyMode='ledger'; ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-money.css') ?>?v=<?= esc(asset_version('assets/css/studio-money.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-create-dialog.css') ?>?v=<?= esc(asset_version('assets/css/studio-create-dialog.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-finance-entry.css') ?>?v=<?= esc(asset_version('assets/css/studio-finance-entry.css')) ?>">
<?php if (!empty($receipt_day)): ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-finance-day.css') ?>?v=<?= esc(asset_version('assets/css/studio-finance-day.css')) ?>">
<?php endif ?>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
require APPPATH . 'Views/components/studio_money_config.php';
$overviewStart = $overview_start ?? date('Y-m-01');
$overviewEnd = $overview_end ?? date('Y-m-d');
$analysisPeriod = http_build_query(['start_date' => $overviewStart, 'end_date' => $overviewEnd]);
?>
<div class="money-workspace money-overview" data-money-view="<?= esc(lang('Finance.view'), 'attr') ?>">
<header class="money-heading"><div><h1><?= esc(lang('Studio.moneyWorkspace')) ?></h1><p><?= esc(lang('Studio.moneyContext')) ?></p></div></header>
<?= view('components/studio_workflow_navigation',['teamEarnings'=>!empty($teamEarnings),'workflowArea'=>'money','analysisPeriod'=>$analysisPeriod,'can_access_finance_reports'=>$can_access_finance_reports??false]) ?>
<?php if(empty($financeRetry) && session('error')): ?><p class="money-warning" role="alert"><?= esc(session('error')) ?></p><?php endif; ?>
<?php
$canReceive = $moneyConfig['permissions']['edit'];
include APPPATH . 'Views/layouts/partials/studio_platform_context.php';
$canCorrectInvoice = $canReceive && $moneyConfig['permissions']['view'] && !session('global_mode')
    && (!session('is_impersonating') || $studioImpersonating);
$canRefund = $canCorrectInvoice && \App\Libraries\ImpersonationVisit::allowsClinicWork($studioImpersonating);
$canCorrectReceipts = $canRefund && ($receipt_corrections_enabled ?? false) === true;
$canRecord = $v4Can('finance', 'create');
?>
<div class="money-action-bar">
<?php if ($canReceive || $canRecord): ?>
<section class="money-task-panel"><h2><?= esc(lang('Studio.moneyStartTask')) ?></h2>
    <?php if ($canReceive): ?><a class="money-task-choice" href="<?= base_url('finance/statements?kind=patient&task=receive') ?>"><?= $studioIcon('wallet') ?><span><?= esc(lang('Finance.receiveInvoicePayment')) ?></span></a><?php endif ?>
    <?php if ($canRefund): ?><a class="money-task-choice" href="#refund-source"><?= $studioIcon('receipt') ?><span><?= esc(lang('ReceiptLink.refund')) ?></span></a><?php endif ?>
    <?php if ($canRecord): ?>
        <?php foreach ([['finance/create?transaction_type=invoice', 'Studio.startPatientInvoice', 'document'], ['finance/expenses/create', 'Studio.startClinicExpense', 'receipt']] as [$url, $label, $icon]): ?><a href="<?= esc(workflow_context_url($url, 'finance'), 'attr') ?>" class="money-task-choice"><?= $studioIcon($icon) ?><span><?= esc(lang($label)) ?></span></a><?php endforeach ?>
    <?php endif ?>
</section>
<?php endif ?>
<?php if (!empty($teamEarnings)): ?>
<section class="money-task-panel money-task-panel--secondary"><h2><?= esc(lang('Studio.partnerWorkspace')) ?></h2><a class="money-task-choice" href="<?= base_url('finance/payouts') ?>"><?= $studioIcon('people') ?><span><?= esc(lang('Studio.providerBalances')) ?></span></a></section>
<?php endif ?>
</div>
<?php if (!empty($receipt_day)): ?>
    <?= view('finance/partials/receipts_today', ['day' => $receipt_day, 'receipts' => $daily_receipts,
        'period' => ['start_date' => $overviewStart, 'end_date' => $overviewEnd], 'canCorrect' => $canCorrectReceipts,
        'canCorrectInvoice' => $canRefund, 'canCount' => $canRecord && !session('global_mode')
            && \App\Libraries\ImpersonationVisit::allowsClinicWork($studioImpersonating),
        'drawerMessage' => session('drawer_message')]) ?>
<?php endif ?>
<?php if (!empty($periodControl)): ?>
    <?= view('finance/partials/period', $periodControl) ?>
<?php endif ?>
<?php if ($moneyConfig['statsUrl']): ?>
<section class="money-summary-panel" aria-labelledby="money-overview-title">
    <header><h2 id="money-overview-title" tabindex="-1"><?= esc(lang('Finance.clinicOverview')) ?></h2>
        <?php if (!empty($can_access_finance_reports) && $v4Can('finance', 'reports')): ?>
            <a class="button secondary" href="<?= esc(base_url('finance/reports?' . $analysisPeriod), 'attr') ?>"><?= esc(lang('Studio.financialAnalysis')) ?></a>
        <?php endif ?>
        <button class="button secondary money-stats-retry" aria-describedby="money-stats-feedback" type="button" hidden><?= esc(lang('Studio.retry')) ?></button></header>
    <form class="analysis-period money-overview-period" method="get" action="<?= base_url('finance') ?>#money-overview-title">
        <?php foreach (['start_date' => [$overviewStart, 'startDate'], 'end_date' => [$overviewEnd, 'endDate']] as $name => [$value, $label]): ?>
            <div class="form-field"><label for="money-<?= $name ?>"><?= esc(lang('Finance.' . $label)) ?></label><input type="date" name="<?= $name ?>" id="money-<?= $name ?>" value="<?= esc($value, 'attr') ?>" required dir="ltr"></div>
        <?php endforeach ?>
        <button class="button secondary" type="submit"><?= esc(lang('Finance.filter')) ?></button>
    </form>
    <p id="money-stats-feedback" class="money-stats-feedback" role="status"></p>
    <p class="money-print-unavailable"><?= esc(lang('Finance.overviewUnavailable')) ?> <bdi dir="ltr"><?= esc(formatDate($overviewStart) . ' · ' . formatDate($overviewEnd)) ?></bdi></p>
    <dl><?php foreach ([
        ['money_received_formatted', 'moneyReceived', false],
        ['money_paid_formatted', 'moneyPaid', false],
        ['recorded_funds_formatted', 'recordedFunds', true],
        ['patients_owe_formatted', 'patientsOwe', true],
        ['clinic_owes_formatted', 'clinicOwes', true],
    ] as [$key, $label, $closing]): ?>
        <div><dt><?= esc(lang('Finance.' . $label)) ?><small class="money-summary-date"><?= esc($closing ? lang('Finance.balanceAsOf', ['date' => formatDate($overviewEnd)]) : formatDate($overviewStart) . ' · ' . formatDate($overviewEnd)) ?></small></dt><dd dir="ltr" data-money-stat="<?= $key ?>"><?= esc(lang('Studio.loadingList')) ?></dd></div>
    <?php endforeach ?></dl>
    <p class="money-context-note"><?= esc(lang('Finance.overviewScopeHelp')) ?></p>
</section>
<?php endif ?>
<?php if ($canRecord): ?>
        <section class="money-more-actions"><h3 class="section-heading"><?= esc(lang('Finance.moreMoneyActions')) ?></h3><div>
            <a class="money-task-choice" href="<?= esc(workflow_context_url('finance/create?transaction_type=payment', 'finance'), 'attr') ?>"><?= esc(lang('Finance.otherMoneyReceived')) ?></a>
            <a class="money-task-choice" data-native-create="full-page" href="<?= esc(workflow_context_url('finance/expenses/create?category=laboratory', 'finance'), 'attr') ?>"><?= esc(lang('Finance.recordLabBill')) ?></a>
            <?php if (isset($expense_category_options['salaries'])): ?>
            <a class="money-task-choice" data-native-create="full-page" href="<?= esc(workflow_context_url('finance/expenses/create?category=salaries', 'finance'), 'attr') ?>"><?= esc(lang('Finance.recordSalary')) ?></a>
            <?php endif ?>
        </div></section>
<?php endif ?>
<div class="money-overview-ledger">
<?php if (!empty($teamEarnings) && $moneyConfig['permissions']['export']): ?>
    <div class="money-export-actions">
        <button type="button" class="button secondary" data-money-export><?= esc(lang('Studio.exportPage')) ?></button>
        <button type="button" class="button secondary" data-money-print><?= $studioIcon('print') ?><?= esc(lang('Studio.printPage')) ?></button>
    </div>
<?php endif ?>
<?php if ($canRefund): ?>
    <p class="money-context-note" id="refund-source" tabindex="-1">
        <?= esc(lang($canCorrectReceipts ? 'ReceiptLink.linkRefund' : 'ReceiptLink.refundPaused')) ?>
    </p>
<?php endif ?>
<?= view('components/studio_money_table',['moneyMode'=>$moneyMode]) ?></div>
<?= view('components/studio_money_drawer',['moneyMode'=>$moneyMode]) ?></div>
<?= view('finance/partials/studio_create_dialog',$this->getData()) ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-money.js') ?>?v=<?= esc(asset_version('assets/js/studio-money.js')) ?>" defer></script>
<?php if (!empty($receipt_day)): ?>
<script src="<?= base_url('assets/js/studio-finance-day.js') ?>?v=<?= esc(asset_version('assets/js/studio-finance-day.js')) ?>" defer></script>
<?php endif ?>
<?= $this->endSection() ?>
