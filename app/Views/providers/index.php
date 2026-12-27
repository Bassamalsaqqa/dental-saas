<?php
helper('asset');
include APPPATH.'Views/layouts/partials/view_permissions.php';
include APPPATH.'Views/layouts/partials/studio_icons.php';
$moneyMode = 'partners';
$inventory = $v4Can('inventory', 'view');
$finance = !empty($teamFinance) && $v4Can('finance', 'view');
$canAddSupplier = $inventory && $v4Can('inventory', 'edit');
$heading = provider_directory_label($v4Can);
$summary = [];
if ($inventory) {
    $summary['total_combined'] = $finance ? 'Provider.allProviders' : 'Provider.filterSuppliers';
    $summary['active_suppliers'] = 'Provider.activeSuppliers';
}
if ($finance) {
    $summary['total_providers'] = 'Provider.clinicalProviders';
    $summary['outstanding_label'] = 'Provider.sharesDue';
}
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<?php foreach (['studio-forms', 'studio-money', 'studio-providers'] as $style): ?>
    <link rel="stylesheet" href="<?= base_url("assets/css/$style.css") ?>?v=<?= esc(asset_version("assets/css/$style.css")) ?>">
<?php endforeach; ?>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="money-workspace provider-directory"
     data-directory-scope="<?= $inventory && $finance ? 'both' : ($inventory ? 'supplier' : 'clinical_provider') ?>"
     data-status-label="<?= esc(lang('Provider.colStatus'), 'attr') ?>"
     data-back-label="<?= esc(lang('Provider.backToList'), 'attr') ?>"
     data-activity-label="<?= esc(lang('Provider.lastActivity'), 'attr') ?>">
    <header class="money-heading">
        <div>
            <h1><?= esc(lang($heading)) ?></h1>
            <p><?= esc(lang($inventory && $finance ? 'Provider.directoryHelp' :
                ($inventory ? 'Provider.supplierHelp' : 'Provider.providerHelp'))) ?></p>
        </div>
        <?php if ($canAddSupplier): ?>
            <button type="button" class="button primary" data-dialog="money-supplier-dialog">
                <?= $studioIcon('plus') ?><?= esc(lang('Provider.addSupplier')) ?>
            </button>
        <?php endif; ?>
    </header>
    <?= view('components/studio_workflow_navigation', ['teamEarnings'=>$finance,'workflowArea'=>'partners']) ?>
    <section class="money-partner-summary">
        <p class="money-stats-feedback" role="status"></p>
        <dl tabindex="-1">
            <?php foreach ($summary as $key => $label): ?>
                <div><dt><?= esc(lang($label)) ?></dt>
                    <dd data-money-stat="<?= $key ?>" dir="auto"><?= esc(lang('Studio.loadingList')) ?></dd></div>
            <?php endforeach; ?>
        </dl>
        <button type="button" class="button secondary money-stats-retry" hidden><?= esc(lang('Studio.retryTotals')) ?></button>
    </section>
    <?= view('components/studio_money_table',['moneyMode'=>$moneyMode]) ?>
    <div class="provider-empty" hidden
         data-all="<?= esc(lang('Provider.noRecords'), 'attr') ?>"
         data-supplier="<?= esc(lang('Provider.noSuppliers'), 'attr') ?>"
         data-shares="<?= esc(lang('Provider.noPayouts'), 'attr') ?>"
         data-no-match="<?= esc(lang('Provider.noMatching'), 'attr') ?>">
        <p role="status"></p>
        <button type="button" class="button secondary"><?= esc(lang('Provider.clearSearch')) ?></button>
    </div>
    <?php if ($canAddSupplier): ?>
        <dialog id="money-supplier-dialog" class="help-dialog" aria-labelledby="money-supplier-title">
            <header>
                <h2 id="money-supplier-title"><?= esc(lang('Provider.addSupplier')) ?></h2>
                <button type="button" class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'), 'attr') ?>"><?= $studioIcon('close') ?></button>
            </header>
            <form class="studio-form money-supplier-form" id="money-supplier-form" method="post" action="<?= base_url('inventory/suppliers/quick-create') ?>">
                <?= csrf_field() ?>
                <?= view('components/studio_context') ?>
                <p><?= esc(lang('Studio.supplierQuickHelp')) ?></p>
                <div class="form-grid">
                    <?php foreach (['name'=>'supplierName', 'contact_person'=>'contactPerson', 'phone'=>'phone', 'email'=>'email'] as $name => $label): ?>
                        <div class="form-field <?= $name === 'name' ? 'form-field--wide' : '' ?>">
                            <label for="money-supplier-<?= $name ?>"><?= esc(lang('Provider.' . $label)) ?></label>
                            <input name="<?= $name ?>" id="money-supplier-<?= $name ?>"
                                   type="<?= $name === 'email' ? 'email' : ($name === 'phone' ? 'tel' : 'text') ?>"
                                   dir="<?= in_array($name, ['phone', 'email'], true) ? 'ltr' : 'auto' ?>"
                                   maxlength="<?= $name === 'phone' ? 50 : 150 ?>"
                                   <?= $name === 'name' ? 'required minlength="2" autofocus' : '' ?>>
                        </div>
                    <?php endforeach; ?>
                </div>
                <p data-supplier-error class="money-feedback" role="alert" tabindex="-1" hidden></p>
                <footer>
                    <button class="button secondary" data-close type="button"><?= esc(lang('Studio.cancel')) ?></button>
                    <button class="button primary" type="submit"><?= esc(lang('Provider.createSupplier')) ?></button>
                </footer>
            </form>
        </dialog>
    <?php endif; ?>
    <?= view('components/studio_money_drawer', ['moneyMode'=>$moneyMode]) ?>
    <?= view('components/studio_money_config', ['moneyMode'=>$moneyMode]) ?>
</div>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/studio-money.js') ?>?v=<?= esc(asset_version('assets/js/studio-money.js')) ?>" defer></script>
<script src="<?= base_url('assets/js/studio-providers.js') ?>?v=<?= esc(asset_version('assets/js/studio-providers.js')) ?>" defer></script>
<?= $this->endSection() ?>
