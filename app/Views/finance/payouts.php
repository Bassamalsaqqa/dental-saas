<?php helper('asset');include APPPATH.'Views/layouts/partials/studio_icons.php';$moneyMode='payouts';$stats=$stats??[]; ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-money.css') ?>?v=<?= esc(asset_version('assets/css/studio-money.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="money-workspace"><header class="money-heading"><div><h1><?= esc(lang('Studio.payoutPageTitle')) ?></h1><p><?= esc(lang('Studio.payoutReviewHelp')) ?></p></div><a class="button secondary" href="<?= base_url('finance') ?>"><?= esc(lang('Studio.moneyWorkspace')) ?></a></header>
<?= view('components/studio_workflow_navigation',['teamEarnings'=>true,'workflowArea'=>'partners']) ?>
<a class="button secondary" href="<?= site_url('finance/statements?kind=provider') ?>"><?= esc(lang('Finance.statementProvider')) ?> · <?= esc(lang('Finance.accountStatements')) ?></a>

<?php foreach (!empty($canEditTeamFinance) ? ($differences ?? []) : [] as $id=>$difference): ?>
<section class="form-section" id="difference-<?= (int)$id ?>">
    <h2><?= esc(\App\Services\ProviderDifference::label($difference['amount'],$difference['currency'])) ?></h2>
    <a href="<?= esc(site_url('finance/'.$difference['finance']).'#provider-allocation-'.$id,'attr') ?>">
        <?= esc($difference['name']) ?> · <?= esc(formatDate($difference['date'])) ?>
    </a>
    <?php if ($difference['pending']): ?><p><?= esc(lang('Finance.awaitingOffset')) ?></p><?php endif ?>
    <form class="form-field" method="post" action="<?= esc(site_url('finance/payouts/'.$id.'/difference'),'attr') ?>">
        <?= csrf_field() ?><?= view('components/studio_context') ?>
        <input type="hidden" name="revision" value="<?= esc($difference['revision'],'attr') ?>">
        <?php if ($difference['next']): ?>
            <label><input type="radio" name="choice" value="deduct" required>
                <?= esc(lang('Finance.deductNext',[$difference['deduct'],$difference['currency'],formatDate($difference['nextDate'])])) ?>
            </label>
        <?php elseif ($difference['doctor'] && !$difference['pending']): ?>
            <label><input type="radio" name="choice" value="defer" required> <?= esc(lang('Finance.difference_defer')) ?></label>
        <?php endif ?>
        <?php foreach (['cash','bank_transfer','absorb'] as $choice): ?>
            <label><input type="radio" name="choice" value="<?= $choice ?>" required> <?= esc(lang('Finance.difference_'.$choice)) ?></label>
        <?php endforeach ?>
        <label><input type="checkbox" name="confirmed" value="1" required> <?= esc(lang('Finance.confirmDifference')) ?></label>
        <button type="submit" class="button secondary"><?= esc(lang('Finance.saveDifference')) ?></button>
    </form>
</section>
<?php endforeach ?>
<section data-payout-reviews aria-live="polite" hidden></section>
<section class="money-partner-summary"><dl><?php foreach(['total_provider_share'=>'Finance.providerShareTotal','total_provider_paid'=>'Studio.paidInHistory','total_provider_balance'=>'Studio.amountOwedNow','total_clinic_share'=>'Finance.clinicShareTotal'] as $key=>$label): ?><div><dt><?= esc(lang($label)) ?></dt><dd><?php if(empty($stats['currency_buckets'])): ?><?= esc(\App\Services\ProviderCurrencySummary::format($stats,$key)) ?><?php else: ?><?php $currencyPart=0;foreach($stats['currency_buckets'] as $currency=>$bucket): ?><bdi class="money-native-amount" dir="ltr"><?php if($currencyPart++>0): ?><span aria-hidden="true"> / </span><?php endif; ?><?= esc(\App\Services\ProviderCurrencySummary::native($bucket[$key]??null,$currency)) ?></bdi><?php endforeach; ?><?php endif; ?></dd></div><?php endforeach; ?></dl><section class="money-accounting-note"><h3 class="section-heading"><?= esc(lang('Studio.financialContext')) ?></h3><p><?= esc(lang('Finance.providerCurrencyWarning')) ?></p><p><?= esc(lang('Finance.providerVoidBalanceHelp')) ?></p><p><?= esc(lang('Finance.providerPayoutsGuidance')) ?></p></section></section>
<?= view('components/studio_money_table',['moneyMode'=>$moneyMode]) ?>
<?= view('components/studio_money_drawer',['moneyMode'=>$moneyMode,'canEditTeamFinance'=>!empty($canEditTeamFinance)]) ?><?= view('components/studio_money_config',['moneyMode'=>$moneyMode,'canEditTeamFinance'=>!empty($canEditTeamFinance),'reviewScope'=>$reviewScope??null,'outstandingReviews'=>$outstandingReviews??[]]) ?></div>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-money.js') ?>?v=<?= esc(asset_version('assets/js/studio-money.js')) ?>" defer></script><?= $this->endSection() ?>
