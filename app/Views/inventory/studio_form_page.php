<?php helper('asset');include APPPATH.'Views/layouts/partials/studio_icons.php'; ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-items.css') ?>?v=<?= esc(asset_version('assets/css/studio-items.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php $target=$editing?'inventory/'.(int)$item['id']:'inventory';$back=workflow_cancel($target,$return_to??$target);$errors=is_array(session('errors'))?session('errors'):[]; ?>
<header class="page-title-row registration-heading"><h1><?= esc(lang($editing?'Inventory.editItem':'Inventory.addNewInventoryItem')) ?></h1><a class="button secondary" href="<?= esc($back,'attr') ?>"><?= esc(lang($editing?'Studio.back':'Inventory.backToInventory')) ?></a></header>
<?php if(session('error')||$errors): ?><section class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus><h2><?= esc(lang('Studio.checkFields')) ?></h2><?php if(session('error')): ?><p><?= esc(session('error')) ?></p><?php endif; ?><ul><?php foreach($errors as $key=>$message): ?><li><a href="#<?= esc($key,'attr') ?>"><?= esc($message) ?></a></li><?php endforeach; ?></ul></section><?php endif; ?>
<?php if ($editing && !empty($reviewRequired)): ?>
    <a class="button secondary" href="<?= base_url('inventory/movements?inventory_id='.(int) $item['id']) ?>"><?= esc(lang('Inventory.itemMovements')) ?></a>
<?php endif ?>
<form class="studio-form" action="<?= base_url($editing?$target.'/update':'inventory/store') ?>" method="post" data-unsaved-form<?= !empty($languageRetry) && !empty(session('_ci_old_input')['post']) ? ' data-recovered' : '' ?>>
<?php if ($editing): ?><input type="hidden" name="record_revision" value="<?= esc($record_revision ?? '', 'attr') ?>"><?php endif ?>
<?= csrf_field() ?>
<?= view('components/studio_context') ?><?php if(!empty($return_to)): ?><input type="hidden" name="return_to" value="<?= esc($return_to,'attr') ?>"><?php endif; ?>
<?= view('inventory/partials/studio_item_fields',['editing'=>$editing,'item'=>$item??[],'categories'=>$categories??[],'supplier_directory'=>$supplier_directory??[],'preferred_supplier_link'=>$preferred_supplier_link??[],'currencies'=>$currencies??['ILS']]) ?>
<footer class="form-actions task-actions">
<button class="button primary" type="submit"><?= esc(lang($editing?'Inventory.updateItem':'Inventory.addItem')) ?></button>
<a class="button secondary" href="<?= esc($back,'attr') ?>" data-form-cancel><?= esc(lang('UI.cancel')) ?></a>
</footer></form>
<?php require APPPATH . 'Views/components/form_discard_dialog.php'; ?>
<?= view('inventory/partials/studio_supplier_dialog') ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-forms.js') ?>?v=<?= esc(asset_version('assets/js/studio-forms.js')) ?>" defer></script><script src="<?= base_url('assets/js/studio-items.js') ?>?v=<?= esc(asset_version('assets/js/studio-items.js')) ?>" defer></script><?= $this->endSection() ?>
