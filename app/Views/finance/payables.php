<?php helper('asset');include APPPATH.'Views/layouts/partials/studio_icons.php';$moneyMode='payables';$rows=$rows??[];$summary=$summary??[];$aging_summary=$aging_summary??[]; ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-money.css') ?>?v=<?= esc(asset_version('assets/css/studio-money.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
require APPPATH . 'Views/components/studio_money_config.php';
$canRecordBill = $v4Can('finance', 'create');
?>
<div class="money-workspace"><header class="money-heading"><div><h1><?= esc(lang('Studio.supplierBills')) ?></h1><p><?= esc(lang('Studio.payableReviewHelp')) ?></p></div>
<?php if ($canRecordBill || $moneyConfig['permissions']['export']): ?>
    <nav class="money-export-actions">
        <?php if ($canRecordBill): ?>
            <a class="button primary" href="<?= esc(workflow_context_url('finance/expenses/create','finance/payables'),'attr') ?>"><?= $studioIcon('plus') ?><?= esc(lang('Finance.recordBill')) ?></a>
        <?php endif ?>
        <?php if ($moneyConfig['permissions']['export']): ?>
            <button type="button" class="button secondary" data-money-export><?= esc(lang('Studio.exportPage')) ?></button>
            <button type="button" class="button secondary" data-money-print><?= esc(lang('Studio.printPage')) ?></button>
        <?php endif ?>
    </nav>
<?php endif ?>
</header>
<?= view('components/studio_workflow_navigation',['teamEarnings'=>true,'workflowArea'=>'money','can_access_finance_reports'=>$can_access_finance_reports??false]) ?>
<form method="get" action="<?= base_url('finance/payables') ?>" class="analysis-period"><div class="form-field"><label for="bill-as-of"><?= esc(lang('Finance.asOfDate')) ?></label><input type="date" id="bill-as-of" name="as_of" value="<?= esc($as_of_date??date('Y-m-d'),'attr') ?>"></div><button type="submit" class="button primary"><?= esc(lang('Finance.filter')) ?></button></form>
<section class="money-partner-summary"><dl><?php foreach(['open_balance'=>'outstandingPayable','open_count'=>'openBills','overdue_count'=>'overdueBills','overdue_balance'=>'overdueBalance'] as $key=>$label): ?><div><dt><?= esc(lang('Finance.'.$label)) ?></dt><dd><?= esc(str_contains($key,'count')?number_format((int)($summary[$key]??0)):(isset($summary[$key])?formatCurrency((float)$summary[$key]):lang('Finance.historicalBalanceUnavailable'))) ?></dd></div><?php endforeach; ?></dl><p class="money-context-note"><?= esc(lang('Studio.payablesLoadedWindow',['count'=>count($rows)])) ?></p><?php if (!empty($aging_summary['unknown_count'])): ?><p class="money-warning"><?= esc(lang('Finance.historicalBalanceEvidenceGap')) ?></p><?php endif; ?><section class="money-accounting-note"><h3 class="section-heading"><?= esc(lang('Finance.accountsPayableAging')) ?></h3><dl class="analysis-aging"><?php foreach(['current'=>'currentBucket','days_1_30'=>'days1To30','days_31_60'=>'days31To60','days_61_90'=>'days61To90','days_91_plus'=>'days91Plus'] as $key=>$label): ?><div><dt><?= esc(lang('Finance.'.$label)) ?></dt><dd><?= esc(isset($aging_summary[$key]) ? formatCurrency($aging_summary[$key]) : lang('Finance.historicalBalanceUnavailable')) ?></dd></div><?php endforeach; ?></dl></section></section>
<?= view('components/studio_money_table',['moneyMode'=>$moneyMode]) ?><?= view('components/studio_money_drawer',['moneyMode'=>$moneyMode]) ?></div>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-money.js') ?>?v=<?= esc(asset_version('assets/js/studio-money.js')) ?>" defer></script><?= $this->endSection() ?>
