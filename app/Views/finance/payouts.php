<?php helper('asset');include APPPATH.'Views/layouts/partials/studio_icons.php';$moneyMode='payouts';$stats=$stats??[]; ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-money.css') ?>?v=<?= esc(asset_version('assets/css/studio-money.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="money-workspace"><header class="money-heading"><div><h1><?= esc(lang('Studio.payoutPageTitle')) ?></h1><p><?= esc(lang('Studio.payoutReviewHelp')) ?></p></div><a class="button secondary" href="<?= base_url('finance') ?>"><?= esc(lang('Studio.moneyWorkspace')) ?></a></header>
<?= view('components/studio_workflow_navigation',['workflowArea'=>'partners']) ?>
<a class="button secondary" href="<?= site_url('finance/statements?kind=provider') ?>"><?= esc(lang('Finance.statementProvider')) ?> · <?= esc(lang('Finance.accountStatements')) ?></a>

<section data-payout-reviews aria-live="polite" hidden></section>
<section class="money-partner-summary"><dl><?php foreach(['total_provider_share'=>'Finance.providerShareTotal','total_provider_paid'=>'Studio.paidInHistory','total_provider_balance'=>'Studio.amountOwedNow','total_clinic_share'=>'Finance.clinicShareTotal'] as $key=>$label): ?><div><dt><?= esc(lang($label)) ?></dt><dd><?php if(empty($stats['currency_buckets'])): ?><?= esc(\App\Services\ProviderCurrencySummary::format($stats,$key)) ?><?php else: ?><?php $currencyPart=0;foreach($stats['currency_buckets'] as $currency=>$bucket): ?><bdi class="money-native-amount" dir="ltr"><?php if($currencyPart++>0): ?><span aria-hidden="true"> / </span><?php endif; ?><?= esc(\App\Services\ProviderCurrencySummary::native($bucket[$key]??null,$currency)) ?></bdi><?php endforeach; ?><?php endif; ?></dd></div><?php endforeach; ?></dl><section class="money-accounting-note"><h3 class="section-heading"><?= esc(lang('Studio.financialContext')) ?></h3><p><?= esc(lang('Finance.providerCurrencyWarning')) ?></p><p><?= esc(lang('Finance.providerVoidBalanceHelp')) ?></p><p><?= esc(lang('Finance.providerPayoutsGuidance')) ?></p></section></section>
<?= view('components/studio_money_table',['moneyMode'=>$moneyMode]) ?>
<?= view('components/studio_money_drawer',['moneyMode'=>$moneyMode]) ?><?= view('components/studio_money_config',['moneyMode'=>$moneyMode,'reviewScope'=>$reviewScope??null,'outstandingReviews'=>$outstandingReviews??[]]) ?></div>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-money.js') ?>?v=<?= esc(asset_version('assets/js/studio-money.js')) ?>" defer></script><?= $this->endSection() ?>
