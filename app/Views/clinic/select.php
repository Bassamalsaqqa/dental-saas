<?= $this->extend('layouts/studio_access') ?>
<?= $this->section('content') ?>
<?php include APPPATH.'Views/layouts/partials/studio_icons.php'; ?>
<header>
<h2>
<?= esc(lang('Studio.chooseClinic')) ?>
</h2>
<p>
<?= esc(lang('Studio.chooseClinicHelp')) ?>
</p>
</header>
<?php if(session('error')): ?>
<div class="access-message" role="alert" tabindex="-1" autofocus>
<?= esc(session('error')) ?>
</div>
<?php endif; ?>
<?= form_open('clinic/select',['class'=>'access-clinics']) ?>
<?php $clinicNameCounts = array_count_values(array_map('trim', array_column($clinics, 'clinic_name'))); ?>
<?php foreach($clinics as $clinic): ?>
<button type="submit" name="clinic_id" value="<?= esc($clinic['clinic_id'],'attr') ?>" class="access-clinic">
<?= $studioIcon('clinic') ?>
<span>
<strong>
<?php if ($clinicNameCounts[trim($clinic['clinic_name'])] > 1): ?>
<bdi dir="ltr">#<?= (int) $clinic['clinic_id'] ?></bdi>
<?php endif ?>
<bdi><?= esc($clinic['clinic_name']) ?></bdi>
</strong>
<small>
<?= esc(lang('Studio.selectClinicAction')) ?>
</small>
</span>
</button>
<?php endforeach; ?>
<?= form_close() ?>
<div class="access-actions">
<?php include APPPATH . 'Views/clinic/platform_entry.php'; ?>
<form method="post" action="<?= base_url('auth/logout') ?>"><?= csrf_field() ?><button type="submit" class="access-button secondary">
<?= esc(lang('Studio.signOut')) ?>
</button></form>
</div>
<?= $this->endSection() ?>
